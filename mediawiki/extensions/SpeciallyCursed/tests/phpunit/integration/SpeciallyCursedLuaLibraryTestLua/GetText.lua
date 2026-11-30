local p = {}

function p.noDefault()
    return mw.ext.SpeciallyCursed.request.getText('test')
end

function p.defaultToDef()
    return mw.ext.SpeciallyCursed.request.getText('test', 'def')
end

function p.main(frame)
	local subpage = frame:getParent().args[1]
	return p[subpage]()
end

return p
