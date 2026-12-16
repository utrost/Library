-- SPDX-License-Identifier: AGPL-3.0-or-later
local ffi = require("ffi")
local http = require("socket.http")
local https = require("ssl.https")
local json = require("rapidjson")
local ltn12 = require("ltn12")
local socketutil = require("socketutil")
local url = require("socket.url")

local Transport = {}

-- LuaSec verifies the chain with verify=peer. Match the requested host separately
-- before allowing LuaSocket to send credentials or annotations.
local function tlsSocket()
    ffi.cdef[[
        void *BIO_new_mem_buf(const void *, int);
        void *PEM_read_bio_X509(void *, void *, void *, void *);
        int BIO_free(void *);
        void X509_free(void *);
        int X509_check_host(void *, const char *, size_t, unsigned int, char **);
        int X509_check_ip_asc(void *, const char *, unsigned int);
    ]]
    local crypto = ffi.loadlib("crypto", "57")
    local cafile
    for _, path in ipairs({os.getenv("SSL_CERT_FILE") or "", "/etc/ssl/certs/ca-certificates.crt",
        "/etc/ssl/cert.pem", "/etc/pki/tls/certs/ca-bundle.crt"}) do
        local file = io.open(path, "rb")
        if file then cafile = path; file:close(); break end
    end
    local build = https.tcp{
        verify = "peer", cafile = cafile,
        capath = os.getenv("SSL_CERT_DIR") or "/etc/ssl/certs",
        options = {"all", "no_sslv2", "no_sslv3", "no_tlsv1", "no_tlsv1_1"},
    }
    return function()
        local conn = build()
        local connect = conn.connect
        function conn:connect(host, port)
            connect(self, host, port)
            local pem = assert(self:getpeercertificate()):pem()
            local bio = crypto.BIO_new_mem_buf(pem, #pem)
            if bio == nil then self:close(); return nil, "TLS certificate unavailable" end
            local cert = crypto.PEM_read_bio_X509(bio, nil, nil, nil)
            crypto.BIO_free(bio)
            if cert == nil then self:close(); return nil, "TLS certificate unavailable" end
            local ip = host:find(":", 1, true) or host:match("^%d+%.%d+%.%d+%.%d+$")
            local valid = ip and crypto.X509_check_ip_asc(cert, host, 0)
                or crypto.X509_check_host(cert, host, #host, 0, nil)
            crypto.X509_free(cert)
            if valid ~= 1 then self:close(); return nil, "TLS host does not match" end
            return 1
        end
        return conn
    end
end

function Transport.request(settings, document, body)
    local target = settings.custom_server:gsub("/+$", "") .. "/syncs/annotations/" .. document
    local parsed = url.parse(target)
    assert(parsed and parsed.host and not parsed.userinfo and not parsed.fragment and not parsed.query)
    assert(parsed.scheme == "https" or parsed.scheme == "http")
    local data = json.encode(body)
    local chunks, total = {}, 0
    local options = {
        url = target, method = "POST", redirect = false,
        headers = {
            ["X-Auth-User"] = settings.username, ["X-Auth-Key"] = settings.userkey,
            ["Content-Type"] = "application/json", ["Content-Length"] = #data, Accept = "application/json",
        },
        source = ltn12.source.string(data),
        sink = function(chunk)
            if chunk then
                total = total + #chunk
                if total > 262144 then return nil, "Response too large" end
                chunks[#chunks + 1] = chunk
            end
            return 1
        end,
    }
    if parsed.scheme == "https" then options.create = tlsSocket() end
    socketutil:set_timeout(10, 25)
    local ok, completed, status = pcall(http.request, options)
    socketutil:reset_timeout()
    if not ok or not completed then return nil, 0 end
    status = tonumber(status)
    if status ~= 200 then return nil, status end
    local decoded, response = pcall(json.decode, table.concat(chunks))
    if not decoded or type(response) ~= "table" or response.version ~= 1
        or type(response.binding) ~= "string" or type(response.collection) ~= "string"
        or type(response.sequence) ~= "number" or type(response.entries) ~= "table" then return nil, 0 end
    return response
end

return Transport
