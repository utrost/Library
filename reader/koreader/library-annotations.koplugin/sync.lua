-- SPDX-License-Identifier: AGPL-3.0-or-later
local sha = require("ffi/sha2")
local util = require("util")
local json = require("rapidjson")

local Sync = {}
Sync.__index = Sync
local KEY = "nextcloud_library_annotations_v1"

function Sync:new(ui, request)
    return setmetatable({ui = ui, document = ui.document, request = request, fragments = {}, searches = {}}, self)
end

local function token()
    local source = assert(io.open("/dev/urandom", "rb"))
    local bytes = source:read(16)
    source:close()
    assert(bytes and #bytes == 16)
    return (bytes:gsub(".", function(byte) return string.format("%02x", byte:byte()) end))
end

local function quote(text)
    return text:gsub("\194\160", " "):gsub("%s+", " "):match("^%s*(.-)%s*$")
end

local function idOf(item)
    return item.library_annotation_id
end

local function signature(item)
    return item and sha.sha256(json.encode({item.pos0, item.pos1, item.note or "", item.text or ""})) or false
end

local function nativeMark(item)
    return item.drawer and type(item.pos0) == "string" and type(item.pos1) == "string"
end

function Sync:save(state)
    self.ui.doc_settings:saveSetting(KEY, state)
    self.ui.doc_settings:saveSetting("annotations", self.ui.annotation.annotations)
    self.ui.doc_settings:flush()
end

function Sync:resource(pointer)
    local fragment = pointer:match("^(/body%[?%d*%]?/DocFragment%[?%d*%]?)")
    if not fragment then return end
    if self.fragments[fragment] == nil then
        local html = self.document:getHTMLFromXPointer(fragment, 0, false)
        local header = type(html) == "string" and html:match("^<DocFragment[^>]*>")
        local source = header and header:match(' Source="([^"]+)"')
        self.fragments[fragment] = source and sha.sha256(util.htmlEntitiesToUtf8(source)) or false
    end
    return self.fragments[fragment] or nil
end

function Sync:hits(resource, text)
    local bucket = self.searches[text]
    if bucket == nil then
        bucket = {}
        local matches = self.document:findAllText(text, false, 0, 257, false, 0) or {}
        if #matches <= 256 then
            for _, hit in ipairs(matches) do
                local source = self:resource(hit.start)
                if source and source == self:resource(hit["end"]) and hit.matched_text and quote(hit.matched_text) == text then
                    bucket[source] = bucket[source] or {}
                    table.insert(bucket[source], hit)
                end
            end
        end
        self.searches[text] = bucket
    end
    return bucket[resource] or {}
end

function Sync:anchor(item)
    local resource = self:resource(item.pos0)
    if not resource or resource ~= self:resource(item.pos1) then return end
    local selection = self.document:getTextFromXPointers(item.pos0, item.pos1, false)
    local text = type(selection) == "table" and selection.text or selection
    if type(text) ~= "string" then return end
    text = quote(text)
    if text == "" or #text > 16000 then return end
    local hits = self:hits(resource, text)
    for index, hit in ipairs(hits) do
        if self.document:compareXPointers(hit.start, item.pos0) == 0
            and self.document:compareXPointers(hit["end"], item.pos1) == 0 then
            return {resource = resource, quote = text, occurrence = index - 1, total = #hits}
        end
    end
end

function Sync:nativeEntries()
    local items = {}
    for _, item in ipairs(self.ui.annotation.annotations) do
        if nativeMark(item) then
            local id = idOf(item)
            if not id or not id:match("^[0-9a-f]+$") or #id ~= 32 or items[id] then
                id = token()
                item.library_annotation_id = id
            end
            items[id] = item
        end
    end
    return items
end

function Sync:propose(items, tracked)
    local changes, skip = {}, {}
    local function add(change)
        if #changes == 24 then skip[change.id] = true; return end
        changes[#changes + 1] = change
    end
    for id, item in pairs(items) do
        local previous = tracked[id]
        if not previous or signature(item) ~= previous.signature then
            local anchor = self:anchor(item)
            if anchor then
                local note = item.note or ""
                local kind = note ~= "" and "note" or "highlight"
                add{id = id, base = previous and previous.version or "", delete = false,
                    anchor = anchor, kind = kind, note = note}
            else
                skip[id] = true
            end
        end
    end
    for id, previous in pairs(tracked) do
        if not items[id] then add{id = id, base = previous.version, delete = true} end
    end
    return changes, skip
end

function Sync:apply(state, items, snapshot, skip)
    local tracked = state.tracked
    local active, replace, desired = {}, {}, {}
    local conflicts, unmatched = 0, 0
    for _, id in ipairs(snapshot.held or {}) do
        active[id] = true
        skip[id] = true
    end
    for _, result in ipairs(snapshot.results or {}) do
        if result.status == "conflict" or result.status == "kept" then conflicts = conflicts + 1 end
        if result.status == "unmatched" then skip[result.id] = true end
    end
    for _, remote in ipairs(snapshot.entries) do
        local id = remote.id
        active[id] = true
        if not skip[id] then
            local unchanged = items[id] and tracked[id] and tracked[id].version == remote.version
                and tracked[id].signature == signature(items[id])
            if not unchanged then
                local anchor = remote.anchor
                local hits = self:hits(anchor.resource, anchor.quote)
                local hit = #hits == anchor.total and hits[anchor.occurrence + 1]
                if hit then
                    replace[id] = true
                    desired[#desired + 1] = {remote = remote, hit = hit}
                else
                    skip[id] = true
                end
            end
        end
    end
    for id in pairs(tracked) do
        if not active[id] and not skip[id] then
            replace[id] = true
            tracked[id] = nil
        end
    end
    local annotations = self.ui.annotation.annotations
    for index = #annotations, 1, -1 do
        local item = annotations[index]
        if replace[idOf(item)] and items[idOf(item)] == item then
            self.ui.bookmark:removeItem(item, index)
        end
    end
    for _, operation in ipairs(desired) do
        local remote, hit = operation.remote, operation.hit
        local old = items[remote.id]
        local item = {
            library_annotation_id = remote.id, page = hit.start, pos0 = hit.start, pos1 = hit["end"],
            text = remote.anchor.quote, note = remote.note ~= "" and remote.note or nil,
            drawer = old and old.drawer or "lighten", color = old and old.color or nil,
            datetime = old and old.datetime or nil,
            chapter = self.ui.toc:getTocTitleByPage(hit.start),
        }
        local index = self.ui.annotation:addItem(item)
        self.ui:handleEvent(require("ui/event"):new("AnnotationsModified", {
            item, index_modified = index, nb_highlights_added = item.note and 0 or 1,
            nb_notes_added = item.note and 1 or 0,
        }))
        tracked[remote.id] = {version = remote.version, signature = signature(item)}
    end
    for _ in pairs(skip) do unmatched = unmatched + 1 end
    return conflicts, unmatched
end

function Sync:run()
    local file = self.document.file
    local digest = assert(util.partialMD5(file))
    local input = assert(io.open(file, "rb"))
    local size = input:seek("end")
    if not size or size < 1 or size > 2147483648 then input:close(); return nil, 422 end
    input:seek("set")
    local hash = sha.sha256()
    for chunk in function() return input:read(131072) end do hash(chunk) end
    input:close()
    local full = hash()
    local state = self.ui.doc_settings:readSetting(KEY) or {tracked = {}, sequence = 0}
    local function exchange(body)
        body.sha256 = full
        body.binding = state.binding or ""
        return self.request(digest, body)
    end
    if not state.binding then
        local snapshot, status = exchange({})
        if not snapshot then return nil, status end
        state.binding = snapshot.binding
        state.collection = snapshot.collection
        state.sequence = snapshot.sequence
    end
    local items = self:nativeEntries()
    local changes, skip = self:propose(items, state.tracked)
    local pending = state.pending
    local late = {}
    if pending then
        for _, change in ipairs(pending.changes) do
            if signature(items[change.id]) ~= pending.signatures[change.id] then late[change.id] = true end
        end
    elseif #changes > 0 then
        pending = {sequence = state.sequence + 1, changes = changes, signatures = {}}
        for _, change in ipairs(changes) do pending.signatures[change.id] = signature(items[change.id]) end
        state.pending = pending
    end
    self:save(state)
    local snapshot, status = exchange(pending and {sequence = pending.sequence, changes = pending.changes} or {})
    if not snapshot then
        if status == 409 and state.collection then
            local fresh = self.request(digest, {sha256 = full})
            if fresh and fresh.collection == state.collection
                and (fresh.binding ~= state.binding or fresh.sequence ~= state.sequence) then
                state.binding, state.sequence, state.pending = fresh.binding, fresh.sequence, nil
                self:save(state)
                return {retry = true}
            end
        end
        return nil, status
    end
    state.sequence, state.pending = snapshot.sequence, nil
    if next(late) then
        -- A request may have committed before its response was lost. Keep the edits
        -- made since then and base the next exchange on the last applied snapshot.
        self:save(state)
        return {retry = true}
    end
    local conflicts, unmatched = self:apply(state, items, snapshot, skip)
    self:save(state)
    return {conflicts = conflicts, unmatched = unmatched}
end

return Sync
