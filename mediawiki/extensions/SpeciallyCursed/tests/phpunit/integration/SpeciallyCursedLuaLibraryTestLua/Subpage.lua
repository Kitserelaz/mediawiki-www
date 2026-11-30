local p = {}

function p.main(frame)
	local subpage = frame:getParent().args[1]
	return mw.dumpObject(subpage)
end

return p
