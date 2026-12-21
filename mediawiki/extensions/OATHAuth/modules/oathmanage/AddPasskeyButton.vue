<template>
	<cdx-message v-if="supportsPasskeys === false" type="notice">
		{{ $i18n( 'oathauth-passkeys-unsupported' ) }}
	</cdx-message>
	<cdx-button
		:disabled="supportsPasskeys === false"
		@click.prevent="open = true"
	>
		{{ $i18n( 'oathauth-passkeys-add' ) }}
	</cdx-button>
	<add-passkey-dialog v-model:open="open"></add-passkey-dialog>
</template>

<script>
const { defineComponent, ref } = require( 'vue' );
const { CdxButton, CdxMessage } = require( './codex.js' );
const AddPasskeyDialog = require( './AddPasskeyDialog.vue' );

module.exports = exports = defineComponent( {
	components: {
		CdxButton,
		CdxMessage,
		AddPasskeyDialog
	},
	setup() {
		const open = ref( false );
		// External and synced passkeys can work without a platform authenticator.
		const supportsPasskeys = !!window.PublicKeyCredential;

		return {
			supportsPasskeys,
			open
		};
	}
} );
</script>
