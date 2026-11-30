local p = {}

function p.main()
	local input = mw.ext.SpeciallyCursed.request.getText('input')
	return mw.ext.SpeciallyCursed.escapeHtml(input)
end

return p
