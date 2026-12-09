-- Disposable KOReader user patch. The stock document engine opens the EPUB supplied on the command line.
local UIManager = require("ui/uimanager")
local function run()
    local reader = assert(require("apps/reader/readerui").instance, "fixture did not open")
    local plugin = assert(reader.kosync, "progress plugin unavailable")
    local digest = assert(plugin:getDocumentDigest(), "missing stock document digest")
    package.path = "plugins/kosync.koplugin/?.lua;" .. package.path
    local client = require("KOSyncClient"):new{
        custom_url = os.getenv("SYNC_SERVER"), service_spec = "plugins/kosync.koplugin/api.json",
    }
    -- The stock transport also runs synchronously on devices without the Turbo looper.
    UIManager.looper = nil
    local login, key = os.getenv("SYNC_LOGIN"), os.getenv("SYNC_KEY")
    assert(client:authorize(login, key), "device login")
    local saved
    client:get_progress(login, key, digest, function(ok, body)
        if ok then saved = body end
    end)
    assert(saved, "pull failed")
    if os.getenv("SYNC_ACTION") == "push" then
        local pages = reader.document:getPageCount()
        assert(pages > 2, "fixture must have at least three reader pages")
        reader.rolling:onGotoPage(math.ceil(pages / 2))
        local progress = assert(plugin:getLastProgress())
        local percentage = plugin:getLastPercent()
        assert(percentage > 0 and percentage < 1, "interior book position")
        local pushed = false
        client:update_progress(login, key, digest, nil, progress, percentage, "Device A", "fixture-a", function(ok)
            pushed = ok
        end)
        assert(pushed, "push failed")
        print("STOCK_SYNC_PASS push")
    else
        assert(saved.device_id == "fixture-a" and saved.progress and saved.percentage > 0, "missing first device position")
        local target = reader.document:getPageFromXPointer(saved.progress)
        assert(target > 1, "saved place resolves within fixture")
        plugin:syncToProgress(saved.progress)
        assert(reader.rolling:getLastProgress() == saved.progress, "restored XPointer differs")
        assert(reader.document:getCurrentPage() == target, "engine displayed a different page")
        print("STOCK_SYNC_PASS resume page=" .. target)
    end
end
UIManager:scheduleIn(1, function()
    local ok, err = pcall(run)
    if not ok then print("STOCK_SYNC_FAIL", tostring(err)) end
    os.exit(ok and 0 or 1)
end)
