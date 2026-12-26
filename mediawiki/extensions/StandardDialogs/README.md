# StandardDialogs

## Installation
Execute

    composer require hallowelt/standarddialogs dev-REL1_31
within MediaWiki root or add `hallowelt/standarddialogs` to the
`composer.json` file of your project

## Activation
Add

    wfLoadExtension( 'StandardDialogs' );
to your `LocalSettings.php` or the appropriate `settings.d/` file.
## Warnings in the move and delete dialogs

Other extensions can show warnings in the move and delete dialogs, for example when the action changes who can
access a page. Register a module as attribute

    "attributes": {
        "StandardDialogs": {
            "DialogPluginModules": [ "ext.myExtension.dialogWarnings" ]
        }
    }

and add a handler to `ext.standardDialogs.move.warnings` or `ext.standardDialogs.delete.warnings` in it:

    mw.hook( 'ext.standardDialogs.move.warnings' ).add( ( data, add ) => {
        add( new mw.Api().get( /* ... */ ).then( () => [ mw.msg( 'myextension-move-warning' ) ] ) );
    } );

`data` holds `page`, `subpages` (whether subpages are moved or deleted too) and, when moving, `target`. `add` takes
a list of labels (text, jQuery or `OO.ui.HtmlSnippet`) or a promise of one. The hook fires when the dialog opens
and again whenever these values change; only the latest warnings are shown.
