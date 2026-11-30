local p = {}

local function addToP(key, value)
	local tab = p

	while true do
		local dotOffset = string.find(key, '.', 1, true)
		if dotOffset == nil then
			break
		end

		local tabName = string.sub(key, 1, dotOffset - 1)
		tab[tabName] = tab[tabName] or {}
		tab = tab[tabName]

		key = string.sub(key, dotOffset + 1)
	end

	tab[key] = value
end

function p.escapeHtml(str)
	local str = mw.ustring.gsub(str, '([<>&"\'])', {
		['<'] = '&lt;',
		['>'] = '&gt;',
		['&'] = '&amp;',
		['"'] = '&quot;',
		["'"] = '&#x27;',
	})
	return str
end

function p.setupInterface(arguments)
	p.setupInterface = nil

	local php = mw_interface
	mw_interface = nil

	mw = mw or {}
	mw.ext = mw.ext or {}

	for key, value in pairs(php) do
		addToP(key, value)
	end
	for key, value in pairs(arguments) do
		addToP(key, value)
	end

	mw.ext.SpeciallyCursed = p
	package.loaded['mw.ext.SpeciallyCursed'] = p
end

return p
