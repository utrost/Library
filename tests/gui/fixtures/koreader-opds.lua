-- Run as a user patch in a disposable profile of the released KOReader application.
local ok, failure = pcall(function()
    package.path = "plugins/opds.koplugin/?.lua;" .. package.path
    local browser = require("opdsbrowser")
    browser.root_catalog_username = assert(os.getenv("SYNTH_USER"))
    browser.root_catalog_password = assert(os.getenv("SYNTH_PASS"))
    local root = browser:genItemTableFromURL(assert(os.getenv("SYNTH_URL")) .. "/apps/library/opds")
    local search = assert(browser.search_url, "OpenSearch discovery")
    local books
    for _, entry in ipairs(root) do
        if entry.url and entry.url:find("view=books", 1, true) then books = entry.url end
    end
    assert(books, "Books navigation")
    local listing = browser:genItemTableFromURL(books)
    assert(#listing > 0, "Empty acquisition feed")
    local matches = browser:genItemTableFromURL(string.format(search, "Reader"))
    local chosen
    for _, entry in ipairs(matches) do
        if entry.title == "Reader 2" or entry.text == "Reader 2" then
            for _, acquisition in ipairs(entry.acquisitions) do
                if acquisition.type == "application/epub+zip" then chosen = acquisition.href end
            end
        end
    end
    assert(chosen, "Expected Reader 2 in search results")
    local empty = browser:genItemTableFromURL(string.format(search, "AbsentFixtureTitleXYZ"))
    assert(#empty == 0, "Unrelated search returned entries")
    assert(browser:downloadFile(assert(os.getenv("SYNTH_OUTPUT")), chosen,
        browser.root_catalog_username, browser.root_catalog_password), "Download failed")
    print("OPDS browse, discovered search, no results and EPUB acquisition passed")
end)
if not ok then print("Stock client test failed", tostring(failure)) end
os.exit(ok and 0 or 1)
