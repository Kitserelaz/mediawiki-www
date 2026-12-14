# Reproducible farm sources

The farm ships extensions, skins, PHP dependencies and required browser assets as
ordinary tracked files. Docker builds use that checked-out source tree. They do
not depend on embedded repositories, an unpublished submodule commit, or files
left behind in a developer's working directory.

The original repository contained 249 Git links without `.gitmodules`. Those
links could not be reconstructed by CI. The upgrade converted their source and
bundled dependencies to tracked files. Original Git metadata and the original
index remain in the private local upgrade backup; they are not build inputs.
Local environment files, runtime databases, caches and `node_modules` are excluded.

Component upstream ignore rules can hide supplied runtime dependencies, Composer
locks and generated production assets. `upgrade-vendored-build-inputs.json`
records 5,973 such required supplemental files, including OATHAuth/WebAuthn
dependencies and MobileFrontend's compiled resources. They are deliberately
tracked despite those nested ignore rules. The checkout verifier checks their
presence, index entries and hashes, and rejects untracked supplied component
autoloaders. When replacing these dependency/asset trees, update this provenance
list and its hashes together with the source and locks; check for new ignored
runtime files and explicitly add required ones with `git add -f`.

`vendored-source-provenance.json` records the former Git-link identities and the
source fingerprint observed during conversion. Subsequent upgrade targets and
preserved local changes are recorded separately in `upgrade-targets.json` and
the component source-port reports. Conversion fingerprints are historical
provenance, not assertions that later edited source still has the same hash.
The [local extension modifications inventory](LOCAL-EXTENSION-MODIFICATIONS.md)
summarizes known behavior changes, compatibility ports, and source-port records.
The [Wikibase migration guide](WIKIBASE-MIGRATION.md) covers its pinned frontend
sources, isolated checks, and outstanding release limitations.

For future component upgrades, clone upstream outside the source tree and use
`scripts/upgrade-component.py` with an identified baseline, an immutable target
commit and a source-port report. Review conflicts and preserve local changes.
Regenerate affected Composer locks and bundled production dependencies with the
pinned toolchain, then run platform checks, audit and relevant regression gates.
Commit source files, locks, required runtime dependencies and provenance together.

Elastica's 7.3.2 dependency retains a PHP 7 compatibility class named `Match`, a
reserved keyword on PHP 8. After reinstalling that component's dependencies,
apply `git apply patches/elastica-php8-match.patch` from the repository root.
The patch uses a string class alias to retain dynamic legacy callers and the
existing MatchQuery implementation. Its original and patched hashes are recorded
in `upgrade-elastica-source.json`; the checkout verifier rejects an overwritten
patch. The PHP 8.4 regression checks construction and query serialization.

Femiwiki's production icon and OOUI assets are under its `resources/vendor/`
directory because Docker excludes `node_modules`. Their source package identities
come from its npm lockfile and are recorded in `upgrade-femiwiki-assets.json`;
the bundled packages retain their licenses. Updating those dependencies requires
refreshing these assets and compiling their ResourceLoader modules again.

`python3 scripts/verify-checkout.py` checks for missing catalogue/build inputs,
unreconstructable Git links, tracked local credentials and incorrectly cased core
autoload paths. A successful local image build alone does not prove a clean
checkout is reproducible: export the final tracked tree and build/test it too.

For an uncommitted candidate, `python3 scripts/export-clean-checkout.py OUTPUT`
creates a parentless snapshot in a temporary repository and clones it with
`--no-local`. It includes current tracked files and nonignored additions and
deletions, uses exact-case paths, and leaves the working checkout's index and
history unchanged. The resulting clone contains its own Git objects and runs the
checkout verifier before reporting success. Choose an unused output directory
under the ignored private backup directory. This validates a candidate snapshot;
it does not imply that the candidate has been committed or pushed.

Build commands, recorded tree identity, image identities and the limits of this
validation are documented in `UPGRADE-BUILD-VERIFICATION.md`.

## Sources restored for ManageWiki

These extensions are tracked from the upstream commits below. The third-party
extensions without a MediaWiki release branch declare support for MediaWiki 1.43
and later. The Test Wiki smoke suite checks their registration on MediaWiki 1.46.

| Extension | Upstream ref | Commit |
| --- | --- | --- |
| ArticleFeedbackv5 | `REL1_46` | [`83def49392f7`](https://github.com/wikimedia/mediawiki-extensions-ArticleFeedbackv5/commit/83def49392f74fe91d8de1ce4ae26c865b594a19) |
| BreadCrumbs2 | `REL1_46` | [`be6effb9039d`](https://github.com/wikimedia/mediawiki-extensions-BreadCrumbs2/commit/be6effb9039d0aa70aab329686a7264b280c99a0) |
| CommunityConfiguration | `REL1_46` | [`9784a5dd63ca`](https://github.com/wikimedia/mediawiki-extensions-CommunityConfiguration/commit/9784a5dd63ca39c6ea8fd266ba7f192e9a896fe0) |
| DataMaps | `REL1_46` | [`1a8d30716035`](https://github.com/wikimedia/mediawiki-extensions-DataMaps/commit/1a8d307160356be259efd73572fc72bb103ec7a5) |
| EditCountNeue | `REL1_46` | [`e5127797015d`](https://github.com/AlPha5130/mediawiki-extensions-EditCountNeue/commit/e5127797015d10f6581bf6bc3ee3c01955631fdd) |
| EditSimilar | `REL1_46` | [`547691faab59`](https://github.com/wikimedia/mediawiki-extensions-EditSimilar/commit/547691faab597be11f537b3309b55cf9dc5557bf) |
| NumberHeadings | `REL1_46` | [`71a06170d502`](https://github.com/wikimedia/mediawiki-extensions-NumberHeadings/commit/71a06170d502e9c8d359200e81b9ca59c222dc76) |
| RandomImageByCategory | `REL1_46` | [`c0d18e784e19`](https://github.com/wikimedia/mediawiki-extensions-RandomImageByCategory/commit/c0d18e784e19d0347ba319d52aa0a31b61419ba4) |
| RefreshSpecial | `REL1_46` | [`48c786da7201`](https://github.com/wikimedia/mediawiki-extensions-RefreshSpecial/commit/48c786da720151c1fdaca25bf2727b4db9f39338) |
| RobloxAPI | `master` | [`96ac32da21d6`](https://github.com/Roblox-Indie-Wikis/mediawiki-extensions-RobloxAPI/commit/96ac32da21d65edb0e88057e342483a9d74dfc3d) |
| SimpleCalendar | `REL1_46` | [`18df7179d7a9`](https://github.com/wikimedia/mediawiki-extensions-SimpleCalendar/commit/18df7179d7a92fd81ba07d98ea121e78f1ebd13f) |
| SpeciallyCursed | `main` | [`7fbb50c73bd5`](https://git.average.name/BlankEclair/SpeciallyCursed/src/commit/7fbb50c73bd56d9f99ca6b655dfa769a8197efa9) |
| ThemeToggle | `REL1_46` | [`2c07d1aaa0bb`](https://github.com/wikimedia/mediawiki-extensions-ThemeToggle/commit/2c07d1aaa0bbca2bbf730e4a60e61669091b6efe) |
| TitleIcon | `REL1_46` | [`e329050dc492`](https://github.com/wikimedia/mediawiki-extensions-TitleIcon/commit/e329050dc49219a14a59cc59b3f93a82dec67371) |

TitleIcon’s upstream lockfile is tracked here. The nested ignore rule was
removed so the lockfile is included in clean checkouts.

Run `scripts/farm refresh` after deploying these catalog changes so the
extension index and per-wiki metadata use the restored manifests and their names.

## UTVector

The optional ManageWiki skin in `mediawiki/skins/UTVector` is a port of
[utdrwiki/skin at 3fd42579612d](https://github.com/utdrwiki/skin/tree/3fd42579612dcc62cea24f2fae845159f828cf1c)
from `REL1_45_utdr`. Its Vector baseline is `1db65d2f3277040f8ca911e6a2edc41b5f33b01c`.
Keep the GPL license, original credits and the Rubik font license with the runtime files.

The farm always loads Vector. UTVector reads shared Vector messages and supplies
only its own translations. It registers one skin, `utvector`, with separate PHP
namespaces, services, configuration, preferences and ResourceLoader modules.
The common Vector markup classes are retained inside the skin. Preserve the
farm's CentralAuth and Echo behavior when importing upstream changes. Omit the
upstream login and analytics scripts, legacy skin, global font preloads, alert
suppression and new-account skin override.

After refreshing the farm catalog, enable UTVector under ManageWiki's Skins
section. The wiki's default stays unchanged. The header uses the existing
sidebar unless `MediaWiki:Wiki-navigation` defines a menu. Use one star per level
(up to six), with `-|Label` for a non-link heading.

```text
* -|Explore
** Main Page|Home
** Special:RecentChanges|Recent changes
```

### Per-wiki appearance

The [UTVector style references](UTVECTOR-STYLE-REFERENCES.md) explain which
CommonStyles rules UTVector adapted or excluded and why. Each entry includes
the Undertale and Deltarune revision IDs and verified SHA-256 and SHA-1 hashes.

UTVector loads `skins.utvector.theme` on screen, using the skin's light and dark
palettes by default. No background artwork or Gadgets configuration is required.
Edit **MediaWiki:Utvector.css** on the individual wiki to override these defaults.
For example, after uploading the two images, use their file URLs in the rules below.

```css
body.skin-utvector {
    --background-image: url("/w/Special:FilePath/Day.webp");
    --background-size: cover;
    --color-progressive: light-dark(#613597, #d3baff);
    --color-progressive--hover: light-dark(#451775, #eadfff);
    --background-color-progressive: #63309a;
    --background-color-progressive--hover: #50257d;
    --utvector-on-accent: white;
}

html.skin-theme-clientpref-night body.skin-utvector {
    --background-image: url("/w/Special:FilePath/Night.webp");
}

@media (prefers-color-scheme: dark) {
    html.skin-theme-clientpref-os body.skin-utvector {
        --background-image: url("/w/Special:FilePath/Night.webp");
    }
}
```

Use the wiki's actual article path if it differs from `/w/`. The image defaults to
its natural size, centered horizontally, 4px from the top, fixed and non-repeating.
Override `--background-position`, `--background-attachment` and
`--background-repeat` as needed. Set `--background-color-body` for the outer
background and `--background-color-base` for the article surface.
`--color-base` controls regular text. Check contrast in both modes, especially
for links, buttons and column headers. The latter two share the same fill and
`--utvector-on-accent` text color.

Wide mobile wikitables scroll horizontally. Standard list markers, Cite
numbering and article order are preserved. To limit a long reference list,
wrap `<references />` in `<div class="utvector-scroll-references">` and close the
div. Set `--utvector-references-max-height` to change the default `30rem` limit.

Use `[[File:Example.png|class=bg-on-dark outline-on-dark]]` for an image that
needs a backing color and an outline in dark mode. Use `bg-on-light` and
`outline-on-light` in light mode. PortableInfobox supports the same classes
prefixed with `pi-theme-` on the infobox. Gallery thumbnail colors use
`--file-bg` and `--file-bg-hover`. The backing color utilities also use `--file-bg`.

### Verification

Run `node docker/tests/utvector.cjs https://test.nozomi.wiki` with Playwright
Chromium and UTVector enabled on Test Wiki. The test switches skins using
`useskin` and checks the shared stylesheet, appearance preferences, per-wiki
overrides and mobile layout. Sample content and styles exist only in the test
browser. The test does not publish edits.
