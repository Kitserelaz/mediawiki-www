# UTVector style references

Commit `5d2fc5c973dcc4e033fc0b180f033c915cb78ca7` added UTVector’s
[shared screen styles](../mediawiki/skins/UTVector/resources/skins.utvector.styles/theme.less).
The skin serves these rules locally. It fetches no gadgets, artwork or fonts
from the reference wikis. Administrators can [customize each wiki’s appearance](VENDORED-SOURCES.md#per-wiki-appearance)
in `MediaWiki:Utvector.css`.

The sections follow the order in `MediaWiki:Gadgets/CommonStyles.json`.
Each CSS filename corresponds to a `MediaWiki:Gadget-<filename>` page.
Both definitions and six of the nine stylesheets match byte for byte.
Only `Colors.css`, `Background.css` and `References.css` differ between wikis.

Each wiki name links to the current source page. Each revision ID links to the
exact source through that wiki’s MediaWiki API. The hashes cover the original
source text. The first line is SHA-256 and the second is MediaWiki’s SHA-1.
See [Verifying a revision](#verifying-a-revision) to reproduce them.

## CommonStyles.json

Both wikis enable a gadget by default to load nine CSS pages.
UTVector [registers one ResourceLoader module](../mediawiki/skins/UTVector/skin.json#L213-L217)
and [loads it with the skin](../mediawiki/skins/UTVector/skin.json#L78-L83).
This keeps the shared rules available wherever UTVector is enabled without
requiring Gadgets, creating pages on each wiki or changing Vector and Citizen.

| Wiki | Revision | Edited (UTC) | SHA-256<br>SHA-1 |
| --- | ---: | --- | --- |
| [Undertale Wiki](https://undertale.wiki/w/MediaWiki:Gadgets/CommonStyles.json) | [498710](https://undertale.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=498710) | 2026-06-12 | `a03064d1066efa6ee113d94ec96d8bedee942abd54bfb81a1945a7d996a31510`<br>`f67a7b9bca20ddb0fdf0de61f7e70c53d8330e2f` |
| [Deltarune Wiki](https://deltarune.wiki/w/MediaWiki:Gadgets/CommonStyles.json) | [139727](https://deltarune.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=139727) | 2026-06-12 | `a03064d1066efa6ee113d94ec96d8bedee942abd54bfb81a1945a7d996a31510`<br>`f67a7b9bca20ddb0fdf0de61f7e70c53d8330e2f` |

## Colors.css

UTVector reuses its [existing Codex palettes](../mediawiki/skins/UTVector/resources/skins.utvector.styles/CSSCustomProperties.less)
for light, dark and automatic modes, including visited links and status colors.
Undertale uses purple accents at night and blue by day. Deltarune uses cyan
and gold. The shared theme omits both palettes and their image URLs so each
community can choose its own colors and artwork.

`--color-progressive` controls links. Buttons and table headers share
`--background-color-progressive` for the fill and the new `--utvector-on-accent`
for text. Separate controls let a wiki choose a readable label on a custom fill.

| Wiki | Revision | Edited (UTC) | SHA-256<br>SHA-1 |
| --- | ---: | --- | --- |
| [Undertale Wiki](https://undertale.wiki/w/MediaWiki:Gadget-Colors.css) | [502466](https://undertale.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=502466) | 2026-08-22 | `d3159e64b61aab452709b2f0775f63a987e3287ab2ae0d9e7d8152619001dad5`<br>`f09bbe00d51ed1f4062fc49ae0ca5b0827528dc5` |
| [Deltarune Wiki](https://deltarune.wiki/w/MediaWiki:Gadget-Colors.css) | [180034](https://deltarune.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=180034) | 2026-08-08 | `4f8c863a5c994be6461cd25d482c334997dd92cac67bad7e3d83388da60ce83b`<br>`6fb7f84fa36572a7ab456675bfeac1288c794c4e` |

## Background.css

The [body rules](../mediawiki/skins/UTVector/resources/skins.utvector.styles/theme.less#L5-L13)
keep both wikis’ fixed, non-repeating background. Deltarune’s natural image
size and `center 4px` position are the defaults so the artwork keeps its
original scale. A wiki can opt into Undertale’s full-viewport treatment with
`--background-size: cover`.

The skin starts without artwork. A wiki supplies `--background-image` and can
override position, attachment and repetition. The outer background uses
Deltarune’s `--background-color-body` option with UTVector’s neutral fallback
so it can differ from the article surface.

| Wiki | Revision | Edited (UTC) | SHA-256<br>SHA-1 |
| --- | ---: | --- | --- |
| [Undertale Wiki](https://undertale.wiki/w/MediaWiki:Gadget-Background.css) | [484453](https://undertale.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=484453) | 2025-09-08 | `44cabb6fea21ede0ecb98fc842a5f68bc55ad3bd62bf8d19d0ab33f639ec125a`<br>`06e89827c416f235d2a8df8ace7582c68c3163b0` |
| [Deltarune Wiki](https://deltarune.wiki/w/MediaWiki:Gadget-Background.css) | [179908](https://deltarune.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=179908) | 2026-08-07 | `b9e10cba114e3db66f0e5534be42c39c22b7df26d5546a0ce9d5c1f581aee2eb`<br>`2b68721ef1570cfb3942c5cff983fbcc6063a422` |

## Fonts.css

UTVector omits the Determination Mono font declaration. Both sources assume a locally
hosted font file. The skin keeps its [bundled Rubik fonts](../mediawiki/skins/UTVector/resources/skins.utvector.styles/fonts.less)
so every wiki has working typography without installing a game-specific font.

| Wiki | Revision | Edited (UTC) | SHA-256<br>SHA-1 |
| --- | ---: | --- | --- |
| [Undertale Wiki](https://undertale.wiki/w/MediaWiki:Gadget-Fonts.css) | [484454](https://undertale.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=484454) | 2025-09-08 | `855215e51da59b0507130fa719c6f70555c1723801c976484041408162ed36bf`<br>`fa5a4e5bdc6195d83b8f90d9493ea9010680adb6` |
| [Deltarune Wiki](https://deltarune.wiki/w/MediaWiki:Gadget-Fonts.css) | [100836](https://deltarune.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=100836) | 2025-09-18 | `855215e51da59b0507130fa719c6f70555c1723801c976484041408162ed36bf`<br>`fa5a4e5bdc6195d83b8f90d9493ea9010680adb6` |

## Buttons.css

The [button rules](../mediawiki/skins/UTVector/resources/skins.utvector.styles/theme.less#L15-L31)
apply the accent fill and hover color to Search and selected primary or
progressive controls in Codex, MediaWiki UI and OOUI. Both sources remove
button borders and style most enabled buttons. UTVector matches the border
color to the fill to preserve button dimensions. Narrower selectors keep
quiet, destructive and disabled controls visually distinct.

| Wiki | Revision | Edited (UTC) | SHA-256<br>SHA-1 |
| --- | ---: | --- | --- |
| [Undertale Wiki](https://undertale.wiki/w/MediaWiki:Gadget-Buttons.css) | [484455](https://undertale.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=484455) | 2025-09-08 | `128e1b7d6441d41d1295c9e87c31ce54e8c65d45a90fb6d4105d699719bc4e53`<br>`92e75dd86a2c930e95986830db35898f7ac7db1a` |
| [Deltarune Wiki](https://deltarune.wiki/w/MediaWiki:Gadget-Buttons.css) | [100815](https://deltarune.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=100815) | 2025-09-18 | `128e1b7d6441d41d1295c9e87c31ce54e8c65d45a90fb6d4105d699719bc4e53`<br>`92e75dd86a2c930e95986830db35898f7ac7db1a` |

## Tables.css

The [wikitable rules](../mediawiki/skins/UTVector/resources/skins.utvector.styles/theme.less#L33-L73)
keep accent headers and highlight rows targeted by a link. Headers marked
`scope="row"` retain their normal appearance. The skin keeps standard list
markers and desktop table layout so existing articles retain their structure.

At 720px and below, wide tables can scroll horizontally and images, audio
and video fit the available space. The scrolling rule respects `noresize`.
UTVector drops the 200px cell limit and shop-specific sizing to accommodate
different table layouts. Keeping words intact prevents mobile headings from
wrapping one letter per line.

| Wiki | Revision | Edited (UTC) | SHA-256<br>SHA-1 |
| --- | ---: | --- | --- |
| [Undertale Wiki](https://undertale.wiki/w/MediaWiki:Gadget-Tables.css) | [502118](https://undertale.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=502118) | 2026-08-13 | `ef4653dac5eb23c7e0e350cd703543b00c3615d7bbc871cac8196528395f6ce3`<br>`18360e412da5658e909cca30448da131766c1035` |
| [Deltarune Wiki](https://deltarune.wiki/w/MediaWiki:Gadget-Tables.css) | [177358](https://deltarune.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=177358) | 2026-08-02 | `ef4653dac5eb23c7e0e350cd703543b00c3615d7bbc871cac8196528395f6ce3`<br>`18360e412da5658e909cca30448da131766c1035` |

## Formatting.css

UTVector adapted the [gallery backgrounds](../mediawiki/skins/UTVector/resources/skins.utvector.styles/theme.less#L75-L81)
and [image contrast helpers](../mediawiki/skins/UTVector/resources/skins.utvector.styles/theme.less#L98-L133)
for files and PortableInfobox. To keep transparent images visible, editors can
request a background or outline only in the mode that needs it. The skin uses
two overlapping shadows for a softer outline. Automatic mode follows the
reader’s system setting.

Named text colors, character fonts, image flipping, external image sizing and
poem italics were left out. These are editorial choices, and generic classes
such as `.red` or `.dt` could override an existing wiki’s templates.

| Wiki | Revision | Edited (UTC) | SHA-256<br>SHA-1 |
| --- | ---: | --- | --- |
| [Undertale Wiki](https://undertale.wiki/w/MediaWiki:Gadget-Formatting.css) | [502502](https://undertale.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=502502) | 2026-08-24 | `1b4cc61bdf03a5727b9a07601f4c823468551aaaafa42ad8e1d632088b61c2c0`<br>`bd008e0f1ea7eef9f57c076f6d397102590d6169` |
| [Deltarune Wiki](https://deltarune.wiki/w/MediaWiki:Gadget-Formatting.css) | [185728](https://deltarune.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=185728) | 2026-08-23 | `1b4cc61bdf03a5727b9a07601f4c823468551aaaafa42ad8e1d632088b61c2c0`<br>`bd008e0f1ea7eef9f57c076f6d397102590d6169` |

## Leitmotifs.css

UTVector omits the rule that hides the protection warning when editing
Leitmotifs. The reference wikis use it to emphasize a page-specific
edit notice. Other wikis may have a page with the same title and need the
normal warning.

| Wiki | Revision | Edited (UTC) | SHA-256<br>SHA-1 |
| --- | ---: | --- | --- |
| [Undertale Wiki](https://undertale.wiki/w/MediaWiki:Gadget-Leitmotifs.css) | [484462](https://undertale.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=484462) | 2025-09-08 | `78e657b47a670810177b23e1ab26dc1deb364ad51c0e4b4a75fbdb65410852a9`<br>`73164f4034b7f6aad218d5e2e04acb1cfb8aa2ef` |
| [Deltarune Wiki](https://deltarune.wiki/w/MediaWiki:Gadget-Leitmotifs.css) | [100840](https://deltarune.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=100840) | 2025-09-18 | `78e657b47a670810177b23e1ab26dc1deb364ad51c0e4b4a75fbdb65410852a9`<br>`73164f4034b7f6aad218d5e2e04acb1cfb8aa2ef` |

## Intro.css

UTVector omits the mobile rule that visually reorders the first paragraph,
infobox and quotation at widths up to 720px. Communities arrange lead sections
differently. Preserving the source order keeps the visual reading order aligned
with the markup, including for templates that place notices first.

| Wiki | Revision | Edited (UTC) | SHA-256<br>SHA-1 |
| --- | ---: | --- | --- |
| [Undertale Wiki](https://undertale.wiki/w/MediaWiki:Gadget-Intro.css) | [501685](https://undertale.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=501685) | 2026-08-07 | `df57c1851e931a4c8f50d1488d5953a5d773e66a22086602729c48833e614608`<br>`767ccefb4d90b54b36c0aeaff5ba12df49a871cb` |
| [Deltarune Wiki](https://deltarune.wiki/w/MediaWiki:Gadget-Intro.css) | [151477](https://deltarune.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=151477) | 2026-06-28 | `df57c1851e931a4c8f50d1488d5953a5d773e66a22086602729c48833e614608`<br>`767ccefb4d90b54b36c0aeaff5ba12df49a871cb` |

## References.css

The [citation rules](../mediawiki/skins/UTVector/resources/skins.utvector.styles/theme.less#L83-L94)
keep the border and indentation, place them on the right in right-to-left
layouts and wrap long text. Undertale caps all lists at 500px. Deltarune
exempts the `result` group. Both reset column widths. UTVector preserves
Cite’s columns and leaves lists fully visible by default to avoid nested scrolling.

Editors can wrap a list in `.utvector-scroll-references` to enable scrolling
with a `30rem` limit, adjustable via `--utvector-references-max-height`.
UTVector leaves out Deltarune’s uppercase letter numbering for `result`
so each wiki retains its own citation conventions.

| Wiki | Revision | Edited (UTC) | SHA-256<br>SHA-1 |
| --- | ---: | --- | --- |
| [Undertale Wiki](https://undertale.wiki/w/MediaWiki:Gadget-References.css) | [497291](https://undertale.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=497291) | 2026-04-17 | `c4658d04f18d6e7bd7d34b0336921ec1100e4e59b4228c0c52676c0c9deaf1cb`<br>`012515364a0c3ebbade7369eb6f2f0e076eedf6f` |
| [Deltarune Wiki](https://deltarune.wiki/w/MediaWiki:Gadget-References.css) | [164716](https://deltarune.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=164716) | 2026-07-12 | `e48a7f5a0027afc20698080e5d9c0cf82ce5831298e6d5ea8c205b0a48817e9c`<br>`701608ccc59fcb954be8d1ee5a27264cb26c38cc` |

## Verifying a revision

Use the revision link in the table and hash the UTF-8 bytes of the decoded
`slots.main.content` string. Preserve whitespace, line endings and any final
newline. Reformatting the JSON gadget definition or hashing the compiled
ResourceLoader stylesheet changes the digest.

This example checks the Undertale Wiki definition. Replace the domain and
revision ID together to check another file.

```sh
curl -fsSL 'https://undertale.wiki/api.php?action=query&prop=revisions&rvprop=ids%7Ctimestamp%7Csha1%7Ccontent&rvslots=main&format=json&formatversion=2&revids=498710' | python3 -c '
import hashlib, json, sys
page = json.load(sys.stdin)["query"]["pages"][0]
revision = page["revisions"][0]
source = revision["slots"]["main"]["content"].encode("utf-8")
sha1 = hashlib.sha1(source).hexdigest()
assert sha1 == revision["sha1"]
print(page["title"], revision["revid"])
print("SHA-256", hashlib.sha256(source).hexdigest())
print("SHA-1", sha1)
'
```
