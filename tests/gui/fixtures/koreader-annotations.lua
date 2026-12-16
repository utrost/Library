-- Run with the official KOReader Linux release and an isolated KO_HOME.
require("setupkoenv")
G_defaults = require("luadefaults"):open()
G_reader_settings = require("luasettings"):open(os.getenv("KO_HOME") .. "/settings.reader.lua")
local Device = require("device")
local UIManager = require("ui/uimanager")
require("document/canvascontext"):init(Device)
local json = require("rapidjson")
local Event = require("ui/event")
local Registry = require("document/documentregistry")
local ReaderUI = require("apps/reader/readerui")
local plugins = require("pluginloader")
local lfs = require("libs/libkoreader-lfs")
local disabled = {}
for path in lfs.dir("plugins") do
    local name = path:match("^(.*)%.koplugin$")
    if name then disabled[name] = true end
end
G_reader_settings:saveSetting("plugins_disabled", disabled)
local input = json.decode(io.read("*a"))
local reader = ReaderUI:new{dimen = Device.screen:getSize(), document = assert(Registry:openDocument(input.book))}
UIManager:show(reader)
local installed = assert(plugins:getPluginInstance("library-annotations"), "expected installed plugin")
local menu = {}
installed:addToMainMenu(menu)
assert(menu.library_annotations and menu.library_annotations.callback)
local requestSent
local sync = dofile(os.getenv("LIBRARY_KOREADER_PLUGIN") .. "/sync.lua"):new(reader, function(digest, body)
    local transport = dofile(os.getenv("LIBRARY_KOREADER_PLUGIN") .. "/transport.lua")
    local snapshot, code = transport.request(input.settings, digest, body)
    if input.action == "lost" and body.changes then
        assert(snapshot, "expected committed request before simulated response loss")
        requestSent = body
        return nil, 0
    end
    return snapshot, code
end)

local function byNote(note)
    for index, item in ipairs(reader.annotation.annotations) do
        if item.note == note then return item, index end
    end
    error("No annotation with requested note")
end

if input.action == "add" then
    local hits = reader.document:findAllText(input.quote, false, 0, 100, false, 0)
    local hit = assert(hits and hits[input.occurrence or 1], "the selected passage is present")
    reader.annotation:addItem{page=hit.start, pos0=hit.start, pos1=hit["end"],
        text=input.quote, note=input.note, drawer="lighten"}
elseif input.action == "edit" then
    local item = byNote(input.previous)
    item.note = input.note
    reader:handleEvent(Event:new("AnnotationsModified", {item}))
elseif input.action == "remove" then
    local item, index = byNote(input.note)
    reader.bookmark:removeItem(item, index)
elseif input.action == "reopen" then
    local item = byNote(input.note)
    reader.rolling:onGotoXPointer(item.pos0)
    assert(reader.document:getPageFromXPointer(item.pos0) == reader:getCurrentPage())
    local text = reader.document:getTextFromXPointers(item.pos0, item.pos1, false)
    assert((type(text) == "table" and text.text or text):find(input.quote, 1, true))
end
local outcome, status
if input.action == "sync" or input.action == "lost" then outcome, status = sync:run() end
local entries = {}
for _, item in ipairs(reader.annotation.annotations) do
    entries[#entries + 1] = {
        id=item.library_annotation_id, text=item.text, note=item.note, start=item.pos0, finish=item.pos1,
        anchor=type(item.pos0)=="string" and sync:anchor(item) or nil,
    }
end
reader:saveSettings()
print("LIBRARY-RESULT " .. json.encode({entries=entries, outcome=outcome, status=status, sent=requestSent}))
