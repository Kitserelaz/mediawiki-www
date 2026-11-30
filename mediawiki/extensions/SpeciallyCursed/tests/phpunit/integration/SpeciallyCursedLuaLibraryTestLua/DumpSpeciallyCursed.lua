local p = {}

function p.main()
	local values = {
		tostring(mw.ext.SpeciallyCursed.isOurSpecialPage),
		type(mw.ext.SpeciallyCursed.request),
		type(mw.ext.SpeciallyCursed.output),
	}
	return table.concat(values, ' ')
end

return p
