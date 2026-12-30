<?php
declare( strict_types=1 );

/**
 * Adds a structured 5-question pre-lookup prompt to Special:CheckUser and enforces
 * it server-side on POST, writing the answers into CheckUser's native `reason`
 * field so everything is recorded in `cu_log` with zero schema changes or patches.
 */
final class FarmCheckUserPrompt {
    private const CATEGORIES = [
        'Block evasion',
        'Sockpuppetry',
        'Spam / bot ring',
        'Harassment',
        'Compromised account',
        'Other',
    ];

    public static function register(): void {
        $GLOBALS['wgHooks']['BeforePageDisplay'][] = static function ( $out ): void {
            if ( !$out->getTitle() || !$out->getTitle()->isSpecial( 'CheckUser' ) ) {
                return;
            }
            if ( !$out->getUser()->isNamed() ) {
                return;
            }
            $out->addHeadItem( 'cw-cu-prompt-style', self::styleTag() );
            $out->addHTML( self::scriptTag() );
        };

        $GLOBALS['wgHooks']['SpecialPageBeforeExecute'][] = static function ( $special, $subPage ): bool {
            if ( $special->getName() !== 'CheckUser' ) {
                return true;
            }
            $user = $special->getUser();
            if ( !$user->isAllowed( 'checkuser' ) && $user->isAllowed( 'checkuser-hashed' ) ) {
                $target = ( $subPage !== null && $subPage !== '' )
                    ? trim( (string)$subPage )
                    : trim( (string)$special->getRequest()->getVal( 'user', '' ) );
                if ( $target !== '' && (
                    \Wikimedia\IPUtils::isIPAddress( $target )
                    || \Wikimedia\IPUtils::isValidRange( $target )
                ) ) {
                    $target = '';
                }
                $dest = \MediaWiki\SpecialPage\SpecialPage::getTitleFor(
                    'CheckUserHashed',
                    $target !== '' ? $target : null
                );
                $special->getOutput()->redirect( $dest->getFullURL() );
                return false;
            }
            $request = $special->getRequest();
            if ( !$request->wasPosted() ) {
                return true;
            }
            $target = trim( (string)$request->getVal( 'user', '' ) );
            if ( $target === '' ) {
                return true;
            }
            $reason = trim( (string)$request->getVal( 'reason', '' ) );
            if ( self::isStructuredReason( $reason ) ) {
                return true;
            }
            $errors = self::validatePost( $request );
            if ( $errors ) {
                $out = $special->getOutput();
                $out->addHTML(
                    '<div class="cdx-message cdx-message--block cdx-message--error cw-cu-error">'
                    . '<strong>CheckUser lookup blocked:</strong> '
                    . htmlspecialchars( implode( ' ', $errors ), ENT_QUOTES, 'UTF-8' )
                    . '</div>'
                );
                return false;
            }
            return true;
        };
    }

    private static function isStructuredReason( string $reason ): bool {
        return preg_match(
            '/^\[[^\]]+\]\s+Evidence:\s+\S+.*\|\s*Scope:\s+\S+.*\|\s*Confirmed:\s*necessary,\s*confidential/s',
            $reason
        ) === 1;
    }

    /** @return string[] */
    private static function validatePost( $request ): array {
        $errors = [];
        $category = trim( (string)$request->getVal( 'cw_cu_category', '' ) );
        $evidence = trim( (string)$request->getVal( 'cw_cu_evidence', '' ) );
        $scope = trim( (string)$request->getVal( 'cw_cu_scope', '' ) );
        $necessary = $request->getBool( 'cw_cu_necessary' );
        $confidential = $request->getBool( 'cw_cu_confidential' );
        if ( !in_array( $category, self::CATEGORIES, true ) ) {
            $errors[] = 'Select a violation category.';
        }
        if ( $evidence === '' ) {
            $errors[] = 'Provide an evidence or report link.';
        }
        if ( $scope === '' ) {
            $errors[] = 'Briefly state the scope / why these targets are checked.';
        }
        if ( !$necessary ) {
            $errors[] = 'Confirm non-CheckUser evidence alone is insufficient.';
        }
        if ( !$confidential ) {
            $errors[] = 'Confirm confidentiality obligations.';
        }
        return $errors;
    }

    private static function styleTag(): string {
        return '<style>'
            . '.cw-cu-prompt{margin:1rem 0;padding:1rem;border:1px solid #a2a9b1;border-radius:2px;background:#f8f9fa}'
            . '.cw-cu-prompt h3{margin:0 0 .75rem;font-size:1rem}'
            . '.cw-cu-field{margin-bottom:.65rem}'
            . '.cw-cu-field label{display:block;font-weight:600;margin-bottom:.25rem;font-size:.9rem}'
            . '.cw-cu-field select,.cw-cu-field input[type="text"]{width:100%;max-width:36rem;padding:.4rem .5rem;border:1px solid #a2a9b1;border-radius:2px;background:#fff;color:#202122;font-size:.9rem}'
            . '.cw-cu-check{display:flex;align-items:flex-start;gap:.5rem;margin:.4rem 0;font-size:.9rem}'
            . '.cw-cu-check input{margin-top:.2rem}'
            . '.cw-cu-error{margin:.75rem 0;padding:.75rem 1rem;border:1px solid #d73333;background:#fee7e6;color:#202122;border-radius:2px}'
            . '@media (prefers-color-scheme:dark){.cw-cu-prompt{background:#202122;border-color:#54595d;color:#eaecf0}.cw-cu-field select,.cw-cu-field input[type="text"]{background:#101418;border-color:#54595d;color:#eaecf0}.cw-cu-error{background:#3c1f1e;color:#eaecf0}}'
            . '</style>';
    }

    private static function scriptTag(): string {
        $catsJson = json_encode( self::CATEGORIES, JSON_UNESCAPED_SLASHES );
        return <<<HTML
<script>
(function () {
    function mount() {
        var form = document.getElementById('checkuserform');
        if (!form || document.getElementById('cw-cu-prompt')) return;
        var reasonInput = form.querySelector('input[name="reason"], textarea[name="reason"]');
        var submitWrap = form.querySelector('button[type="submit"], input[type="submit"]');
        if (!reasonInput || !submitWrap) return;

        var box = document.createElement('fieldset');
        box.id = 'cw-cu-prompt';
        box.className = 'cw-cu-prompt';

        var heading = document.createElement('h3');
        heading.textContent = 'Pre-lookup justification (required)';
        box.appendChild(heading);

        var cats = {$catsJson};
        var catWrap = document.createElement('div');
        catWrap.className = 'cw-cu-field';
        catWrap.innerHTML = '<label for="cw_cu_category">1. Violation category</label>';
        var catSel = document.createElement('select');
        catSel.id = 'cw_cu_category';
        catSel.name = 'cw_cu_category';
        catSel.required = true;
        var emptyOpt = document.createElement('option');
        emptyOpt.value = '';
        emptyOpt.textContent = 'Select a category…';
        catSel.appendChild(emptyOpt);
        cats.forEach(function (c) {
            var o = document.createElement('option');
            o.value = c;
            o.textContent = c;
            catSel.appendChild(o);
        });
        catWrap.appendChild(catSel);
        box.appendChild(catWrap);

        var evWrap = document.createElement('div');
        evWrap.className = 'cw-cu-field';
        evWrap.innerHTML = '<label for="cw_cu_evidence">2. Link to evidence or report</label>'
            + '<input type="text" id="cw_cu_evidence" name="cw_cu_evidence" required placeholder="Diff, talk thread, ticket, or report URL">';
        box.appendChild(evWrap);

        var scWrap = document.createElement('div');
        scWrap.className = 'cw-cu-field';
        scWrap.innerHTML = '<label for="cw_cu_scope">3. Scope / why these accounts or IPs?</label>'
            + '<input type="text" id="cw_cu_scope" name="cw_cu_scope" required placeholder="Briefly explain the connection and reason for checking">';
        box.appendChild(scWrap);

        var c1 = document.createElement('label');
        c1.className = 'cw-cu-check';
        c1.innerHTML = '<input type="checkbox" id="cw_cu_necessary" name="cw_cu_necessary" value="1" required>'
            + '<span>4. I confirm non-CheckUser evidence alone is not enough to resolve this case.</span>';
        box.appendChild(c1);

        var c2 = document.createElement('label');
        c2.className = 'cw-cu-check';
        c2.innerHTML = '<input type="checkbox" id="cw_cu_confidential" name="cw_cu_confidential" value="1" required>'
            + '<span>5. I will not disclose raw IPs, User-Agents, or private data outside authorized channels.</span>';
        box.appendChild(c2);

        var reasonRow = reasonInput.closest('.oo-ui-fieldLayout') || reasonInput.closest('p') || reasonInput.parentNode;
        reasonInput.removeAttribute('required');
        if (reasonRow && reasonRow.parentNode) {
            reasonRow.parentNode.insertBefore(box, reasonRow);
            reasonRow.style.display = 'none';
        } else {
            var anchor = submitWrap.closest('.oo-ui-fieldLayout') || submitWrap.closest('p') || submitWrap;
            anchor.parentNode.insertBefore(box, anchor);
        }

        form.addEventListener('submit', function () {
            var cat = catSel.value.trim();
            var ev = document.getElementById('cw_cu_evidence').value.trim();
            var sc = document.getElementById('cw_cu_scope').value.trim();
            var nec = document.getElementById('cw_cu_necessary').checked;
            var conf = document.getElementById('cw_cu_confidential').checked;
            if (!cat || !ev || !sc || !nec || !conf) return;
            reasonInput.value = '[' + cat + '] Evidence: ' + ev + ' | Scope: ' + sc + ' | Confirmed: necessary, confidential';
        });
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', mount);
    } else {
        mount();
    }
})();
</script>
HTML;
    }
}
