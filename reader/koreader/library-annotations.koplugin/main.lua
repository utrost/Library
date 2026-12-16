-- SPDX-License-Identifier: AGPL-3.0-or-later
local DataStorage = require("datastorage")
local InfoMessage = require("ui/widget/infomessage")
local LuaSettings = require("luasettings")
local UIManager = require("ui/uimanager")
local WidgetContainer = require("ui/widget/container/widgetcontainer")
local _ = require("gettext")
local T = require("ffi/util").template
local directory = debug.getinfo(1, "S").source:match("^@(.*/)")
local Sync = dofile(directory .. "sync.lua")
local Transport = dofile(directory .. "transport.lua")

local Plugin = WidgetContainer:extend{name = "library_annotations"}

function Plugin:init()
    if self.ui.document and self.ui.rolling and self.ui.document.file:lower():match("%.epub$") then
        self.ui.menu:registerToMainMenu(self)
    end
end

function Plugin:addToMainMenu(menu)
    menu.library_annotations = {text = _("Sync Library highlights and notes"), sorting_hint = "tools",
        callback = function() self:syncAnnotations() end}
end

function Plugin:syncAnnotations()
    local settings = LuaSettings:open(DataStorage:getSettingsDir() .. "/kosync.lua"):readSetting("settings")
    local feedback
    if not settings or not settings.custom_server or not settings.username or not settings.userkey then
        feedback = _("Set your Library server and log in under Progress sync first.")
    else
        local sync = Sync:new(self.ui, function(document, body) return Transport.request(settings, document, body) end)
        local ok, result, status = pcall(sync.run, sync)
        if ok and result then
            if result.retry then feedback = _("Local changes are saved. Sync again to exchange them.")
            elseif result.conflicts > 0 or result.unmatched > 0 then
                feedback = T(_("Sync completed. Conflicts preserved: %1. Passages pending: %2."), result.conflicts, result.unmatched)
            else feedback = _("Library highlights and notes synced.") end
            UIManager:setDirty(self.ui.dialog, "ui")
        elseif status == 404 or status == 409 then
            feedback = _("Check that this exact EPUB is paired in Nextcloud Library, then retry.")
        elseif status == 401 then
            feedback = _("The device login was refused. Check Progress sync settings.")
        elseif status == 422 then
            feedback = _("The EPUB or annotation collection could not be processed.")
        else
            feedback = _("Could not sync Library annotations. Check the connection and try again.")
        end
    end
    UIManager:show(InfoMessage:new{text = feedback})
end

return Plugin
