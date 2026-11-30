local p = {}

function p.main(frame)
	local subpage = frame:getParent().args[1]
	local url = mw.ext.SpeciallyCursed.request.getText('url')

	if subpage then
		mw.ext.SpeciallyCursed.output.redirect(url, subpage)
	else
		mw.ext.SpeciallyCursed.output.redirect(url)
	end
end

return p
