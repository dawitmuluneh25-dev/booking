<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * What the browser receives, as opposed to what the server renders.
 *
 * The stylesheet and the script are served as static files, so no PHP test executes
 * them and a broken one produces a green suite. These assertions are deliberately
 * about properties rather than formatting: the refusal of an offline submission must
 * be content in the page and not a modal, a second press must not send a second
 * request, and disabling the submit control must happen after the browser has built
 * the form data set — the referral page carries its intent on the button itself, so
 * a button disabled too early sends an action of `null`.
 */
final class FrontendDeliveryTest extends TestCase
{
    public function testTheOfflineRefusalIsAnnouncedInThePageRatherThanInAModal(): void
    {
        $script = self::asset('public/assets/js/app.js');

        // `window.alert` blocks the page, is not read in document order, and puts the
        // message in a dialog the reader has to dismiss before seeing the form again.
        // The call is asserted, not the word: the script explains in a comment why it
        // does not use one.
        self::assertStringNotContainsString('window.alert(', $script);
        self::assertStringNotContainsString('alert(', $script);

        self::assertStringContainsString("setAttribute('role', 'alert')", $script);
        // Focusable so the message is read when it appears, and so the keyboard has
        // somewhere to be that is not the button that just refused.
        self::assertStringContainsString("setAttribute('tabindex', '-1')", $script);
        self::assertStringContainsString('offlineNotice.focus();', $script);
    }

    public function testTheOfflineNoticeIsPlacedAboveTheFormItRefuses(): void
    {
        $script = self::asset('public/assets/js/app.js');

        self::assertStringContainsString('form.parentNode.insertBefore(offlineNotice, form)', $script);

        // One notice however many times the button is pressed: a stack of identical
        // alerts pushes the form off a phone screen and reads as several failures.
        self::assertStringContainsString('if (offlineNotice) {', $script);
    }

    public function testTheOfflineNoticeIsRemovedWhenTheConnectionReturns(): void
    {
        $script = self::asset('public/assets/js/app.js');

        self::assertStringContainsString('offlineNotice.parentNode.removeChild(offlineNotice)', $script);

        // Defined once and called from the connectivity renderer and from the
        // back/forward cache path. A warning left on screen after reconnecting is a
        // page that states something untrue about the present.
        self::assertGreaterThanOrEqual(
            2,
            substr_count($script, 'clearOfflineNotice();'),
            'The offline notice is never cleared, so it outlives the condition it describes.',
        );
    }

    public function testTheOfflineNoticeIsClearedEvenWhereThereIsNoStatusElement(): void
    {
        $script = self::asset('public/assets/js/app.js');

        $clear = strpos($script, 'clearOfflineNotice();');
        $guard = strpos($script, 'if (!status || !statusText)');

        self::assertNotFalse($clear);
        self::assertNotFalse($guard);

        // Found by running the script in a real DOM rather than by reading it: the
        // clear used to sit after the guard, so any page without a `#net-status`
        // element kept an offline warning after the connection came back.
        self::assertLessThan(
            $guard,
            $clear,
            'Clearing the offline notice is behind the status-element guard again.',
        );
    }

    public function testASecondPressDoesNotSendASecondRequest(): void
    {
        $script = self::asset('public/assets/js/app.js');

        self::assertStringContainsString("getAttribute('aria-busy') === 'true'", $script);
        self::assertStringContainsString("setAttribute('aria-busy', 'true')", $script);

        // Both refusals — offline, and already leaving — stop the submission rather
        // than merely reporting on it.
        self::assertGreaterThanOrEqual(2, substr_count($script, 'event.preventDefault();'));
    }

    public function testTheSubmitIsNotDisabledUntilTheFormDataSetExists(): void
    {
        $script = self::asset('public/assets/js/app.js');

        $flag = strpos($script, "setAttribute('aria-busy', 'true')");
        $defer = strpos($script, 'window.setTimeout');
        $disable = strpos($script, 'buttons[i].disabled = true');

        self::assertNotFalse($flag);
        self::assertNotFalse($defer);
        self::assertNotFalse($disable);

        // The order is the whole point: the flag is set synchronously so a second
        // press in the same tick is refused, but the control is only disabled inside
        // the deferred task, after the browser has serialised the form.
        self::assertLessThan($defer, $flag, 'The busy flag must be set before the deferral, not with it.');
        self::assertGreaterThan(
            $defer,
            $disable,
            'The submit control is disabled before the deferral, which drops a button-carried value from the POST.',
        );
    }

    public function testTheReferralFormStillCarriesItsIntentOnTheButton(): void
    {
        $template = self::asset('templates/referrals/show.php');

        // This is the premise the deferral above exists for. If the intent moves into
        // a hidden field, the comment in app.js is stale and should be re-derived
        // rather than trusted.
        self::assertStringContainsString('type="submit" name="action"', $template);
    }

    public function testARestoredPageIsNotLeftHoldingADisabledSubmit(): void
    {
        $script = self::asset('public/assets/js/app.js');

        self::assertStringContainsString("'pageshow'", $script);
        // Only a restored page needs the reset; a normal load has no state to clear.
        self::assertStringContainsString('event.persisted', $script);
        self::assertStringContainsString("removeAttribute('aria-busy')", $script);
        self::assertStringContainsString('buttons[j].disabled = false', $script);
    }

    public function testTheBusyStateIsStyledApartFromADisabledButton(): void
    {
        $css = self::asset('public/assets/css/app.css');

        self::assertStringContainsString('form[aria-busy="true"] {', $css);
        self::assertStringContainsString('form[aria-busy="true"] button[type="submit"]', $css);

        // A disabled button means "you may not"; a submit in flight means "you may,
        // and it is happening". Styling both alike teaches the reader to distrust the
        // difference, so the dimming is scoped to the busy form.
        self::assertStringNotContainsString('.button:disabled', $css);
    }

    public function testThePrintStylesheetStripsTheApplicationChrome(): void
    {
        $print = self::printBlock();

        foreach (['.site-header', '.site-footer', '.nav-toggle', '.row-actions', '.toolbar'] as $selector) {
            self::assertStringContainsString($selector, $print);
        }

        // A referral or an appointment slip that breaks across pages mid-table is a
        // record a clinician has to reassemble by hand.
        self::assertStringContainsString('break-inside: avoid', $print);
        self::assertStringContainsString('page-break-inside: avoid', $print);
    }

    public function testTheOfflineRefusalIsNotPrinted(): void
    {
        $print = self::printBlock();

        // Transient by nature: on paper it reads as a standing condition of the
        // record, which it is not.
        self::assertStringContainsString('#offline-submit-notice', $print);
    }

    public function testStaticAssetsGetAnExplicitFreshnessWindow(): void
    {
        $htaccess = self::asset('deploy/htaccess.production');

        // Without this, Apache sends Last-Modified and no Cache-Control and the
        // browser applies heuristic freshness. The service worker is network-first for
        // `/assets/`, but `fetch()` sits above the HTTP cache, so a corrected stylesheet
        // can be answered from disk without a request leaving the device.
        self::assertStringContainsString('Header set Cache-Control "public, max-age=300, must-revalidate"', $htaccess);
        self::assertStringContainsString('<FilesMatch "\.(css|png|svg)$">', $htaccess);
        self::assertStringContainsString('<FilesMatch "^app\.js$">', $htaccess);
    }

    public function testTheServiceWorkerAndManifestAreRevalidatedOnEveryRequest(): void
    {
        $htaccess = self::asset('deploy/htaccess.production');

        $block = strpos($htaccess, '<FilesMatch "^(sw\.js|manifest\.webmanifest)$">');
        self::assertNotFalse($block, 'Nothing pins the freshness of the service worker or the manifest.');

        // A cached service worker keeps its old precache list and its old fetch
        // handler until it is replaced, so a max-age here delays every future release
        // on that device.
        self::assertStringContainsString('no-cache', substr($htaccess, $block, 200));
    }

    public function testNothingInTheEdgeConfigCachesAPhpResponse(): void
    {
        $htaccess = self::asset('deploy/htaccess.production');

        // A `Header set` scoped to `.php` would overwrite the `no-store` the document
        // download sets for itself, turning a clinical file into a revalidatable one.
        self::assertStringNotContainsString('.php$', $htaccess);
    }

    private static function printBlock(): string
    {
        $css = self::asset('public/assets/css/app.css');

        $start = strpos($css, '@media print');
        self::assertNotFalse($start, 'The print stylesheet has disappeared from the stylesheet.');

        return substr($css, $start);
    }

    private static function asset(string $relative): string
    {
        $path = dirname(__DIR__, 2) . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
