# Local extension modifications

This is an inventory of **known** local changes that need review when updating the vendored extensions. It is based on the source-port reports, patch files, migration records and the working-tree catalog repairs present on 2026-10-26. It is not a complete upstream comparison of every extension: absence from this list does not prove an extension is unmodified. A source-port report records differences against its stated baseline, including translations and packaging omissions; those differences are not all intentional product customizations.

## January 2027 manual refresh

The exact upstream commits are in [upgrade-targets.json](upgrade-targets.json).

- Graph and LdapAuthentication use the last functional snapshots before their repositories were emptied. Neither has an active 1.47 release branch. Preserve the Graph Kashmiri locale and translator credits, the LDAP debug guard and the newer cross-spawn lock. These extensions remain archived.
- Only the OOJSPlus translation and Video development lock changed upstream. Keep the MWStake integration and the farm’s category and statistics queries. Neither update changes the upstream support policy.
- The WikiOasisSafety snapshot matches the public source with local contact details, whitespace and IDE-file differences. Preserve the Nozomi contact details and keep IDE files out of the checkout.
- GrowthExperiments and MobileFrontend restore translated messages missing locally. Spoilers 3.0.1 replaces its legacy ESLint file with the flat configuration.
- OATHAuth requires WebAuthn 5.4.1 or later within major version 5. The vendored installation uses 5.4.4 and retains Symfony Serializer 7.4. The farm-specific schema handler is unchanged.

## December 2026 refresh for MediaWiki 1.47.2

The [extension rollout](upgrade-extension-rollout.json) records the comparison bases, target revisions and local differences for the December refresh. Use [upgrade-targets.json](upgrade-targets.json) for the current pins. Reports from previous upgrades still describe the revisions they were written against. The audit uses the tracked pins in preference to leftover component Git directories.

| Extension | Farm behavior and verification |
| --- | --- |
| AWS | Keep private delivery through `img_auth.php` and disable object ACLs on both backends through the 0.15.0 `useACL` option. The [mock upload test](../docker/tests/s3.php) checks ordinary files and avatars. |
| CirrusSearch | Keep the narrow Elasticsearch 7.10 compatibility check in `ConfigUtils` on REL1_47 and the Elastica class alias. On a disposable search wiki configure the index, run both backfill passes, drain jobs, refresh the index and run [the query test](../docker/tests/search.php). |
| ExternalData, CirrusSearch, Lingo and WikibaseEdtf | Ship their component locks and production dependencies. Keep the component autoloaders after core. Retain Composer security blocking when refreshing manifests. |
| Lingo and ImageRating | Retain Lingo's parser output handling and the farm exclusion of the obsolete API hook. Keep ImageRating's linktarget queries. Review these patches before accepting any future upstream replacements. |
| PageImages | MobileFrontend removed the old mobile watchlist and its image hook. Keep the obsolete handler and its registration out of PageImages until both projects agree on the new watchlist. The parser and search thumbnail hooks are unchanged. |
| RequestImport | Upstream renamed ImportDump. Keep the existing directory, the `wfLoadExtension` path and the ResourceLoader path together. The registered name is RequestImport. The shared queue uses `virtual-requestimport` on metawiki. Files go in `request-import` below the private dump directory. Automatic execution stays off. |
| ThemeToggle and UserProfileV2 | Follow the Wikimedia REL1_47 branch for ThemeToggle and the publisher's main branch for UserProfileV2. The standalone release tags predate the installed source histories. |
| WikiForum | Route `BeforeCreateEchoEvent` to the `echo` handler. The main handler owns the parser and schema hooks. Test with Echo loaded. |

### Upgrading existing import queues

For an older MariaDB queue, the [installer](../mediawiki/extensions/ImportDump/includes/Hooks/Handlers/Installer.php) expands the original nine-column schema and creates the handler table. The upstream history column remains a separate update. Back up the shared database and run the farm updater with shared updates enabled. A targeted run uses `php maintenance/run.php update --quick --doshared --wiki=metawiki` in the configured PHP environment. Check that the shared table has 19 columns and that the comments and handler tables are present. Repeating the updater must leave existing requests, privacy flags and comments unchanged. The [repair fixture](../docker/tests/extension-repairs.php) exercises the pages, database fields and private storage on the disposable farm.

## Behavioral and compatibility changes

The [farm integration record](upgrade-farm-ports.json) tracks the coordinated CreateWiki, ManageWiki and ConfirmEdit ports. The isolated CreateWiki suite loads ConfirmEdit and the SkyWikiMagic category helper. Keep explicit cache refreshes and provisioning receipts synchronous when updating CreateWiki. Check the ManageWiki API with multiple wikis, including a private fixture.

| Extension | Local behavior or compatibility change | Evidence / update notes |
| --- | --- | --- |
| AWS, CSS and TemplateStyles | Append all three Composer loaders after core. Match Guzzle, PSR-7, promises, CSS sanitizer and UTF normalization to the core lock. | Verify loaded class paths on a wiki with S3, CSS and TemplateStyles enabled. Regenerate all three extension locks and vendor trees on upgrades. |
| AutoCreatePage | The parser and revision hooks use namespaced MediaWiki 1.47 classes for parsing, imports and page creation. | Preserve the [hook imports](../mediawiki/extensions/AutoCreatePage/src/AutoCreatePageHooks.php). Test Special:Import with plain wikitext and `{{#createpageifnotex:Target\|Content}}`. |
| CentralAuth | Built-in Nozomi wikis check the login hint before rendering. The page display guard skips the redundant script and no-JS pixel. | Keep the [page display guard](../mediawiki/extensions/CentralAuth/includes/Hooks/Handlers/PageDisplayHookHandler.php) in sync with [the server-side hook](../mediawiki/WikiAutoLogin.php) and [auto-login checks](../docker/tests/wiki-autologin.php). |
| DataDump | Preserve the per-type scalar generation count and only delete completed or failed backups of the requested type. | [Upstream 04e6011b](https://github.com/miraheze/DataDump/commit/04e6011b3a40d81988f85055baa5b8b55c1a4858) still lacks both fixes. Run the [XML and ZIP browser checks](../docker/tests/dumps.spec.js) after updates. |
| DiscordAuth | An optional provider-facing redirect URI keeps the registered Discord callback working across the shared login hostname move. | Keep the authorization and token exchange URIs identical. Validate the bound continuation on the actual authentication origin. See [client tests](../mediawiki/extensions/DiscordAuth/tests/phpunit/unit/DiscordClientTest.php). |
| ManageWiki metadata | The bootstrap refresh seeds shared lists only. The full runtime publishes per-wiki settings. | Keep the [DataStore writer](../mediawiki/extensions/ManageWiki/includes/Helpers/DataStore.php) aligned with the [farm readiness check](../docker/mediawiki/provision-metadata.php). The [metadata regression test](../docker/tests/prepared-metadata.php) checks that incomplete writes preserve the previous snapshot. |
| ManageWiki | Fresh farms grant bureaucrats `managewiki-extensions`, `generate-dump`, `view-dump` and `delete-dump` by default. | Preserve the editable [bureaucrat defaults](../mediawiki/extensions/ManageWiki/sql/defaults/mw_permissions.sql) when updating ManageWiki. |
| ManageWiki and ResourceLoader | [ExtensionsModule](../mediawiki/extensions/ManageWiki/includes/Helpers/ExtensionsModule.php) queues a Nozomi host purge after the configuration refresh. [ClientHtml](../mediawiki/includes/ResourceLoader/ClientHtml.php) varies the startup URL by registered module names so browsers fetch the updated list. | Preserve both changes on upgrades. Run `php docker/tests/nozomi-cache.php` and verify that toggling VisualEditor on a test wiki changes the startup URL on reload. |
| SkyWikiMagic | Private wikis require read access to the configured Main Page unless explicitly published through ManageWiki. The private wiki notice replaces the standard read error after MediaWiki has denied access. | Keep the Main Page exception out of both the [read hook](../mediawiki/extensions/SkyWikiMagic/includes/HookHandlers/Main.php) and the [farm defaults](../mediawiki/ConfigSettings.php). Check [private wiki access and login](../docker/tests/auth.spec.js) when updating. |
| MultimediaViewer | Keep navigation hidden for a single image while using the updated `currentIndex`/`imageCount` interface. Existing author-metadata escaping is retained. | [Source port](upgrade-multimediaviewer-source.json); [metadata-panel patch](../patches/multimediaviewer-mmv.ui.metadataPanel.js.patch). Update caller and UI together. |
| OATHAuth | Preserve the custom virtual-domain schema migration logic in `src/Hook/UpdateTables.php` and five recorded translations. A first passkey supports both passwordless login and 2FA. Follow upstream for passkey autofill at login and the explicit button during reauthentication. Keep the recovery-code enrollment form, verified discoverable registration, and last-factor protection. Existing 2FA-only keys stay limited to 2FA. | [Source port](upgrade-oathauth-source.json) and [migration history](UPGRADE-PROGRESS.md). Verify [registration options](../mediawiki/extensions/OATHAuth/tests/phpunit/integration/WebAuthnAuthenticatorTest.php) and test both login paths with the same passkey plus a separate 2FA-only USB key after upgrades. Only passwordless enrollment should require a resident key and user verification. Confirm dependency state independently. |
| PageImages | Wikimedia's REL1_47 processor handles ordinary article images under Parsoid. CloudWiki scores explicit sizes from wikitext and adds infobox candidates in document order. | [Source and test report](upgrade-pageimages-147-source.json). Preserve the [processor changes](../mediawiki/extensions/PageImages/includes/Parsoid/PageImagesDOMProcessor.php) and test framed images and both image orders. For articles missing saved image properties, the [image data refresh script](../mediawiki/extensions/PageImages/maintenance/initImageData.php) rebuilds them per wiki. |
| PortableInfobox | CloudWiki adapts utdrwiki's Parsoid support to the Universal-Omega extension. Both parsers honor `$wgPortableInfoboxUseHeadings`. Parsoid marks generated headings as literal HTML and gives them independent IDs to preserve article sections and anchors. | [Source and test report](upgrade-portableinfobox-source.json). Queue PortableInfobox before Cite and PageImages so both can process its contents. Keep the [integration tests](../mediawiki/extensions/PortableInfobox/tests/phpunit/Parsoid/InfoboxTest.php) when updating either extension. |
| Elastica | Its bundled `ruflin/elastica` PHP 7 `Match` class is adapted for PHP 8 using a string class alias. | [Patch and provenance](upgrade-elastica-source.json); [patch](../patches/elastica-php8-match.patch). The checkout verifier checks the patched hash. |
| EventLogging | Preserve the stylelint-cache preference and load its isolated Composer autoloader after core. | [Target record](upgrade-targets.json). Review lock and vendor contents when regenerating. |
| CreateWiki | Preserve the post-commit Nozomi cache invalidation calls in RemoteWiki and WikiManagerFactory when updating. The farm's creation form passes the canonical URL into WikiManagerFactory so the initial registry row and creation notification retain hyphens independently of the database ID. Local upstream-test ports also support isolated Docker tests. | Preserve the optional `canonicalUrl` argument when updating [WikiManagerFactory](../mediawiki/extensions/CreateWiki/includes/Services/WikiManagerFactory.php) and the [SkyWikiMagic form](../mediawiki/extensions/SkyWikiMagic/includes/SpecialCreateNewWiki.php). See [subdomain checks](../docker/tests/wiki-subdomains.php) and [test-port record](upgrade-upstream-test-ports.json). |
| Comments | A local patch updates maintenance method visibility for the 1.46 API. Its Echo mention formatter also has an uncommitted compatibility port to namespaced Echo classes. | [Maintenance patch](../patches/comments-mediawiki-146-maintenance-visibility.patch); current working-tree changes below. |
| DataTransfer, ImageRating, SemanticMediaWiki, Video, VoteNY | Legacy queries use the 1.46 linktarget/name-table and connection APIs while retaining query output conventions. | [Patch](../patches/mediawiki-146-linktarget-queries.patch); [per-file hashes and recorded test status](upgrade-legacy-schema-source.json). HighlightLinksInCategory now uses its upstream 1.46-compatible query. Do not infer a live-query pass for entries marked pending. |
| Maps | The target record documents retained 10.3.0 source, production dependency repairs, toolchain changes and loading its component autoloader after core. Recent uncommitted edits adapt its Semantic MediaWiki query classes. | [Dependency patch record](upgrade-targets.json); current working-tree changes below. |
| CommentStreams | Keep the farm Composer loader in 10.0.1. ManageWiki provisions all five tables including `cs_associated_pages`. | Test the namespace-page store separately from Moderation. Preserve their catalog conflict. |
| TimedMediaHandler and FlaggedRevs | ManageWiki uses the MySQL schemas under `TimedMediaHandler/sql/mysql` and `FlaggedRevs/includes/backend/schema/mysql`. TimedMediaHandler 1.47 needs getID3 and vtt-vivid. | Check both [pinned sources](upgrade-installer-ports.json), the subtitle round trip and new wiki installs. |
| Semantic MediaWiki | Version 7.5.2 indexes Parsoid annotations and includes the farm's per-wiki cache fixes. Keep the [seed-page linktarget patch](upgrade-semanticmediawiki-source.json) and the root Composer lock in sync. | Update the semantic store and run `SemanticMediaWiki:rebuildData` for wikis upgrading from 7.3. Verify an existing annotation and a newly saved property with a store lookup. |
| Moderation | Allow an import summary only for a silent internal dummy edit with the same content in every slot as the current primary revision. | The [write tests](../docker/tests/extension-repairs.php) use the same flags on a real edit and check that it still enters moderation. |
| Tilesheets and OreDict | Tilesheets requires OreDict. The two schema handlers have distinct class names and load SQL from each extension root. Tile links are a per-parser-output set written on deferred links updates. | Retain the move and deletion hooks and the indexes on new tile link tables. Check repeated icons, ordinary pages and removing the last icon. |
| Video | Use core category queries, collect videos in a separate gallery and match only the video namespace on Special:UnusedVideos. | Preserve the farm statistics changes and linktarget joins when updating the 1.47 branch. |
| DataTransfer | Version 1.8.3 uses PhpSpreadsheet 5.10 and the core-compatible PSR interfaces. Its Composer loader follows core. | Keep the export queries on linktarget and check [recursive category selection](../docker/tests/legacy-linktarget.php). |
| Preloader and TreeAndMenu | Read existing pages through RevisionLookup and WikiPageFactory. Register tree and menu callbacks on each parser and use recursive fragment parsing. | Check templates, sidebar trees, preview reinitialization and the parser functions. |
| LinkCards, LinkTitles, EmbedSpotify, HideSection and Validator | Use MediaWiki's namespaced HTML, title and parser classes. LinkCards validates optional images and row counts. | Patch both Validator copies, including the one under Maps. |
| PageForms | Report the bundled version without a removed SpecialVersion helper. | Retain the farm jsuites release and bundled Leaflet images. |
| Phonos | Use a new Shellbox command for each eSpeak operation and retain error counters. Route the wiki's speech cache through the same backend in Phonos and img_auth.php. | The development image and native installer supply eSpeak and LAME. Exercise voice selection, synthesis, cached readback and playback through the generated URL. |
| DataMaps | Use the 1.47 VisualEditor resources. The Fandom handler inherits the foreign map content class and its JSON constructor. | Keep the existing development tools and test the optional content handler directly. |
| SimpleBlogPage, StandardDialogs and OOJSPlus | Use matching MWStake CommonWebAPIs 6 and Utils 4 packages. ManageWiki supplies the three MySQL index tables for either consumer. | Before switching an existing wiki, check the title index for the wiki ID, leaf title, initial, DB key, language and content model. Rebuild the derived indexes after a schema change. |
| Wikibase, Lexeme and search | Use matching 1.47 sources and GraphQL PHP 15.54.6. The five former JavaScript dependencies now live in the upstream packages directories. Keep Termbox and the pinned new-lexeme tree as ordinary files. | Test the two schema passes, entity writes, search and constraint class loading and the ResourceLoader build together. |
| AdvancedSearch | Disable it alongside its required CirrusSearch provider when the search service is off. | Check both optional search profiles. |
| LinkCards and Popups | Use the mobile Codex breakpoint in LinkCards and the 1.47 Popups dialog styles. | Compile both ResourceLoader modules with the default Vector skin. |
| Eveskin, Tweeki and WMAU | Eveskin uses its exact directory case and omits a missing stylesheet. Use the current page language API in Eveskin and WMAU. Tweeki keeps the farm's template callbacks and custom assets. | Exercise each skin with the PHP render and ResourceLoader fixture. |

The 1.47 revisions are recorded in [upgrade-targets.json](upgrade-targets.json). The Score extension was retired from the farm and the ManageWiki catalog. Existing wiki text is preserved.

Run `python3 scripts/test-testwiki-extensions.py --repairs --search` to check the catalog, run the ManageWiki SQL installer on a disposable wiki and exercise writes in separate configurations. Without `--search`, the two search-dependent cases are disabled.

## Working-tree compatibility edits from the catalog investigation

These edits were uncommitted when this inventory was written. Their presence in this list does not establish that a complete feature or release acceptance test passed. The first isolated registration sweep on 2026-10-26 passed 37 of the 40 previously unresolved entries for available dependencies. CentralNotice, GrowthExperiments, SimpleBlogPage and StandardDialogs reported absent optional providers. After the subsequent Wikibase source and dependency port, the three remaining Wikibase entries passed isolated registration; see [migration evidence](upgrade-wikibase-migration.json). A separate Maps coordinate-query check passed. The broader catalog sweep was stopped after 38 passing entries; it is not a full-catalog pass.

| Extension | Files and change to review on update |
| --- | --- |
| ArticlePlaceholder, Capiunto, SemanticScribunto, VariablesLua | Lua library classes import Scribunto's namespaced `LibraryBase`. |
| ExternalData | Its Lua library imports that base and returns the result of `registerInterface`. |
| UnlinkedWikibase | Its Lua library imports the namespaced Scribunto engine and base class. |
| Comments | `includes/notifications/EchoMentionCommentPresentationModel.php` uses namespaced Echo classes and the current formatter interface. |
| Drafts | The beta hook port from upstream `68e0255af3c1` replaces the removed `EditFilter` hook with `MultiContentSave`. The non-JavaScript draft handler requires a posted Save Draft action with a valid edit token. |
| DynamicPageList3 | `maintenance/CreateTemplate.php` and `CreateView.php` expose `updateSkippedMessage` publicly to match core. |
| Maps | `src/SemanticMW/{AreaDescription,CoordinateDescription,CoordinateValue,KmlPrinter}.php` adapt Semantic MediaWiki return types and preserve coordinate-query parsing through a separate helper. |
| MobileFrontend | `includes/specials/SpecialMobileEditWatchlist.php` declares the `outputSubtitle` return type expected by core. |
| PageProperties | `includes/aliases/Html.php` uses the exact `MediaWiki` namespace casing. The bundled EasyRdf RDF/XML parser uses callable handlers for PHP 8.5 compatibility. |
| RatePage | `RatePageMmvHooks.php` uses the installed MultimediaViewer manifest to wire its click-handling hook. The beta display hooks use MobileFrontend's context to determine the view. |
| Translate | `src/MessageBundleTranslation/MalformedBundle.php` implements the current message-interface return types. |
| WikimediaIncubator | Its manifest and handler use `GetMagicVariableIDs` in place of the removed magic-word hook. |
| Wikibase, WikibaseLexeme | Ported to pinned 1.46 sources with local translations reconciled and missing frontend source trees restored. Their root Composer dependencies were regenerated; the earlier partial client-hook edits are replaced by the corresponding upstream implementation. The data-bridge dependency audit and remaining release gates are recorded in [migration evidence](upgrade-wikibase-migration.json). |

The corresponding fixture and runtime-class scanner changes are in `docker/tests/catalogue-settings.php` and `docker/tests/catalogue-classes.php`. The scanner records absent optional integrations rather than treating them as exercised. These are test infrastructure changes, not extension source modifications.

## Other recorded differences from upstream

The following source-port reports record preserved differences for the named extension. The counts describe report entries, **not necessarily distinct intentional features**. Translation entries include any path containing an `i18n` directory. Other edits exclude translations and deletions. Deletions can overlap translation counts and often reflect the original distribution's packaging. The reports contain exact paths, baseline and target identifiers, and any recorded manual resolutions; use them for a file-by-file review.

| Extension | Recorded entries | Translation paths | Other non-deletion edits | Deletions | Source-port report |
| --- | ---: | ---: | ---: | ---: | --- |
| AbuseFilter | 39 | 26 | 0 | 13 | [upgrade-abusefilter-source.json](upgrade-abusefilter-source.json) |
| AdminLinks | 6 | 5 | 1 | 0 | [upgrade-adminlinks-source.json](upgrade-adminlinks-source.json) |
| CategoryTree | 26 | 17 | 0 | 9 | [upgrade-categorytree-source.json](upgrade-categorytree-source.json) |
| Cite | 120 | 102 | 0 | 18 | [upgrade-cite-source.json](upgrade-cite-source.json) |
| CiteThisPage | 38 | 28 | 1 | 10 | [upgrade-citethispage-source.json](upgrade-citethispage-source.json) |
| CodeEditor | 14 | 1 | 1 | 12 | [upgrade-codeeditor-source.json](upgrade-codeeditor-source.json) |
| CodeMirror | 34 | 33 | 1 | 0 | [upgrade-codemirror-source.json](upgrade-codemirror-source.json) |
| ConfirmEdit | 24 | 7 | 2 | 15 | [upgrade-confirmedit-source.json](upgrade-confirmedit-source.json) |
| DiscussionTools | 115 | 101 | 0 | 14 | [upgrade-discussiontools-source.json](upgrade-discussiontools-source.json) |
| Echo | 42 | 42 | 0 | 0 | [upgrade-echo-source.json](upgrade-echo-source.json) |
| Gadgets | 37 | 29 | 0 | 8 | [upgrade-gadgets-source.json](upgrade-gadgets-source.json) |
| ImageMap | 12 | 1 | 0 | 11 | [upgrade-imagemap-source.json](upgrade-imagemap-source.json) |
| InputBox | 11 | 2 | 0 | 9 | [upgrade-inputbox-source.json](upgrade-inputbox-source.json) |
| IPInfo | 33 | 33 | 0 | 0 | [upgrade-ipinfo-source.json](upgrade-ipinfo-source.json) |
| Linter | 31 | 23 | 0 | 8 | [upgrade-linter-source.json](upgrade-linter-source.json) |
| LoginNotify | 13 | 5 | 0 | 8 | [upgrade-loginnotify-source.json](upgrade-loginnotify-source.json) |
| Math | 26 | 7 | 1 | 18 | [upgrade-math-source.json](upgrade-math-source.json) |
| MultimediaViewer | 40 | 22 | 5 | 14 | [upgrade-multimediaviewer-source.json](upgrade-multimediaviewer-source.json) |
| Nuke | 60 | 49 | 1 | 10 | [upgrade-nuke-source.json](upgrade-nuke-source.json) |
| OATHAuth | 6 | 5 | 1 | 0 | [upgrade-oathauth-source.json](upgrade-oathauth-source.json) |
| PageImages | 11 | 3 | 0 | 8 | [upgrade-pageimages-source.json](upgrade-pageimages-source.json) |
| ParserFunctions | 16 | 7 | 1 | 8 | [upgrade-parserfunctions-source.json](upgrade-parserfunctions-source.json) |
| PdfHandler | 10 | 1 | 1 | 8 | [upgrade-pdfhandler-source.json](upgrade-pdfhandler-source.json) |
| Poem | 9 | 0 | 0 | 9 | [upgrade-poem-source.json](upgrade-poem-source.json) |
| ReplaceText | 18 | 5 | 0 | 13 | [upgrade-replacetext-source.json](upgrade-replacetext-source.json) |
| Scribunto | 2 | 0 | 2 | 0 | [upgrade-scribunto-source.json](upgrade-scribunto-source.json) |
| SecureLinkFixer | 8 | 0 | 0 | 8 | [upgrade-securelinkfixer-source.json](upgrade-securelinkfixer-source.json) |
| SpamBlacklist | 2 | 2 | 0 | 0 | [upgrade-spamblacklist-source.json](upgrade-spamblacklist-source.json) |
| SyntaxHighlight_GeSHi | 21 | 8 | 1 | 12 | [upgrade-syntaxhighlight_geshi-source.json](upgrade-syntaxhighlight_geshi-source.json) |
| TemplateData | 65 | 49 | 2 | 14 | [upgrade-templatedata-source.json](upgrade-templatedata-source.json) |
| TemplateStyles | 9 | 6 | 3 | 0 | [upgrade-templatestyles-source.json](upgrade-templatestyles-source.json) |
| TextExtracts | 12 | 3 | 1 | 8 | [upgrade-textextracts-source.json](upgrade-textextracts-source.json) |
| Thanks | 40 | 26 | 1 | 15 | [upgrade-thanks-source.json](upgrade-thanks-source.json) |
| TitleBlacklist | 22 | 12 | 1 | 9 | [upgrade-titleblacklist-source.json](upgrade-titleblacklist-source.json) |
| VisualEditor | 2606 | 601 | 1984 | 21 | [upgrade-visualeditor-source.json](upgrade-visualeditor-source.json) |
| Wikibase | 394 | 176 | 218 | 23 | [upgrade-wikibase-source.json](upgrade-wikibase-source.json) |
| WikibaseLexeme | 34 | 32 | 2 | 6 | [upgrade-wikibaselexeme-source.json](upgrade-wikibaselexeme-source.json) |
| WikiEditor | 80 | 68 | 1 | 11 | [upgrade-wikieditor-source.json](upgrade-wikieditor-source.json) |

The translation placeholder changes made for Cite and DiscussionTools are separately recorded in [upgrade-translation-contract-migrations.json](upgrade-translation-contract-migrations.json). Source reports with no `preserved_changes` are not listed here; they may still have dependency patches, later edits or unrecorded customizations. In particular, a report count of zero is not proof that replacing an extension wholesale is safe.

## Updating an extension

1. Identify and verify its actual upstream baseline and target commit. Review the relevant report, patches, working-tree diff, local translations, lockfiles and tracked runtime assets; also inspect related farm configuration.
2. Use the three-way source porter described in [VENDORED-SOURCES.md](VENDORED-SOURCES.md). Resolve conflicts explicitly and preserve intentional local behavior; never assume a report's historical baseline describes all later edits.
3. Reconcile Composer/npm locks and bundled dependencies with the rest of the farm. Refresh provenance and checksums when build inputs change. Test both registration and the affected feature, then run the appropriate broader regression and image checks.
4. Update this inventory and the relevant provenance report with the final source identity, changes and actual validation results.
