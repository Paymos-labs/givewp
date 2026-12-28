<?php

declare(strict_types=1);

use Give\Donations\Models\Donation;
use PaymosGivewp\AttemptStore;
use PaymosGivewp\ConnectionStore;
use PaymosGivewp\EventStore;
use PaymosGivewp\Reconciler;

require_once __DIR__ . '/WebhookTest.php';

final class GivewpReconcile
{
    public static function testCrashWindows(): void
    {
        foreach ([
            'before_native' => ['awaiting_native', 0, 0, 0, 1],
            'after_native' => ['awaiting_native', 1, 0, 1, 0],
            'after_note' => ['note_pending', 1, 1, 0, 1],
        ] as $fault => [$stage, $writes, $notes, $receiptUnknown, $effects]) {
            GivewpSettlementFixture::reset();
            GivewpSettlementFixture::$fault = $fault;
            $event = GivewpSettlementFixture::event();
            self::check(GivewpSettlementFixture::deliver($event)->get_status() === 503, 'The interrupted event was acknowledged: ' . $fault);
            $marker = EventStore::projection(1, 'paid');
            self::check($marker['stage'] === $stage && GivewpSettlementFixture::$writes === $writes
                && count(GivewpSettlementFixture::$notes) === $notes, 'The interruption was not recorded in its actual stage: ' . $fault);

            $run = Reconciler::run(1);
            $row = AttemptStore::byId(1);
            $marker = EventStore::projection(1, 'paid');
            self::check($run === ['checked' => 1, 'busy' => 0, 'errors' => 0], 'The bounded worker did not recover the pending result.');
            self::check($row['status'] === 'verified_paid' && Donation::find(51)->status->isComplete() && $marker['stage'] === 'done', 'Recovery did not commit verified native payment.');
            self::check(GivewpSettlementFixture::$writes === 1 && GivewpSettlementFixture::$effects === $effects
                && count(GivewpSettlementFixture::$notes) === 1, 'Recovery repeated the native transition, a native effect or the note.');
            self::check((int) $marker['receipt_delivery_unknown'] === $receiptUnknown
                && $row['review_reason'] === ($receiptUnknown === 1 ? 'receipt_delivery_unknown' : null), 'Receipt delivery uncertainty was lost.');
            self::check(GivewpSettlementFixture::deliver($event)->get_status() === 200
                && GivewpSettlementFixture::deliver($event)->data['result'] === 'duplicate'
                && Reconciler::run(1)['checked'] === 0, 'Recovered work remained uncommitted or was scheduled twice.');
        }

        echo "PASS interrupted native commit and note boundaries without repeated status or receipt effects\n";
    }

    public static function testDisabledConnectionBlocksSettlement(): void
    {
        foreach ([true, false] as $ambiguous) {
            $original = GivewpSettlementFixture::reset(33, $ambiguous, 'sandbox');
            $siteLock = ConnectionStore::lock(7);
            self::check($siteLock->acquire(), 'The fixture connection mutex is unavailable.');
            try {
                ConnectionStore::disable(7, $siteLock);
            } finally {
                $siteLock->release();
            }

            $run = Reconciler::run(1);
            $row = AttemptStore::byId(1);
            self::check($run === ['checked' => 1, 'busy' => 0, 'errors' => 0], 'Reconciler must process due attempt into review after disable.');
            self::check($row['status'] !== 'verified_paid' && $row['generation'] === $original['generation'],
                'Disabled connection must never settle historical attempt.');
            self::check($row['review_reason'] === 'environment_mismatch' && $row['reconcile_after'] === null,
                'Disabled connection must flag review_reason=environment_mismatch and clear reconcile_after.');
            self::check(Donation::find(51)->status->isPending() && EventStore::projection(1, 'paid') === null,
                'Disabled connection must leave donation pending with no paid projection.');
            self::check(GivewpSettlementFixture::$writes === 0 && GivewpSettlementFixture::$notes === []
                && GivewpSettlementFixture::$requests === [],
                'Disabled connection must make zero native writes and zero API reads for payment settlement.');
            self::check(Reconciler::run(1)['checked'] === 0, 'Flagged attempt must not remain scheduled for reconciliation.');
        }

        echo "PASS disabled connection blocks reconciler settlement into review(environment_mismatch)\n";
    }

    public static function testEnvironmentSwitchBlocksSettlement(): void
    {
        // Sandbox open attempt after switching active connection to Live.
        GivewpSettlementFixture::reset(33, false, 'sandbox');
        $siteLock = ConnectionStore::lock(7);
        self::check($siteLock->acquire(), 'The fixture connection mutex is unavailable.');
        try {
            ConnectionStore::connect(7, 'https://example.invalid/shop', 'live', ['live' => [
                'api_key' => 'pk_live_fixture', 'api_secret' => 'sk_live_fixture', 'project_id' => 'prj_fixture',
                'webhook_secret' => 'whsec_live_active',
            ]], $siteLock);
        } finally {
            $siteLock->release();
        }

        $run = Reconciler::run(1);
        $row = AttemptStore::byId(1);
        self::check($run === ['checked' => 1, 'busy' => 0, 'errors' => 0], 'Reconciler must inspect due sandbox attempt.');
        self::check($row['status'] !== 'verified_paid' && $row['review_reason'] === 'environment_mismatch'
            && $row['reconcile_after'] === null,
            'Sandbox attempt reconciled in live mode must route to review(environment_mismatch) with reconcile_after=null.');
        self::check(Donation::find(51)->status->isPending() && EventStore::projection(1, 'paid') === null
            && GivewpSettlementFixture::$writes === 0 && GivewpSettlementFixture::$notes === []
            && GivewpSettlementFixture::$requests === [],
            'Sandbox attempt reconciled in live mode must not complete donation or query Paymos.');

        // Live open attempt after switching active connection to Sandbox.
        GivewpSettlementFixture::reset(33, false, 'live');
        $siteLock = ConnectionStore::lock(7);
        self::check($siteLock->acquire(), 'The fixture connection mutex is unavailable.');
        try {
            ConnectionStore::connect(7, 'https://example.invalid/shop', 'sandbox', ['sandbox' => [
                'api_key' => 'pk_test_fixture', 'api_secret' => 'sk_test_fixture', 'project_id' => 'prj_fixture',
                'webhook_secret' => 'whsec_sandbox_active',
            ]], $siteLock);
        } finally {
            $siteLock->release();
        }

        $runLive = Reconciler::run(1);
        $rowLive = AttemptStore::byId(1);
        self::check($runLive === ['checked' => 1, 'busy' => 0, 'errors' => 0], 'Reconciler must inspect due live attempt.');
        self::check($rowLive['status'] !== 'verified_paid' && $rowLive['review_reason'] === 'environment_mismatch'
            && $rowLive['reconcile_after'] === null,
            'Live attempt reconciled in sandbox mode must route to review(environment_mismatch) without completing.');
        self::check(Donation::find(51)->status->isPending() && EventStore::projection(1, 'paid') === null
            && GivewpSettlementFixture::$writes === 0 && GivewpSettlementFixture::$notes === []
            && GivewpSettlementFixture::$requests === [],
            'Live attempt reconciled in sandbox mode must not complete donation.');

        echo "PASS reconciler blocks settlement after switching between sandbox and live environments\n";
    }

    public static function testMissedTerminalPaymentNeedsReview(): void
    {
        foreach ([
            ['expired', '4', null, 'expired', 'terminal_funded'],
            ['cancelled', '4', null, 'cancelled', 'terminal_funded'],
            ['underpaid', '4', null, 'open', 'terminal_funded'],
            ['expired', '0', time(), 'expired', 'late_payment'],
            ['expired', '0', null, 'expired', null],
        ] as [$status, $paid, $lateAt, $expectedStatus, $expectedReason]) {
            GivewpSettlementFixture::reset(33);
            GivewpSettlementFixture::$invoice['status'] = $status;
            GivewpSettlementFixture::$invoice['paid_late_at'] = $lateAt;
            GivewpSettlementFixture::$invoice['payment']['paid'] = $paid;
            GivewpSettlementFixture::$invoice['payment']['remaining'] = '5';

            $run = Reconciler::run(1);
            $row = AttemptStore::byId(1);
            self::check($run === ['checked' => 1, 'busy' => 0, 'errors' => 0]
                && GivewpSettlementFixture::$requests === ['/v1/invoices/inv_fixture'], 'Terminal recovery did not use one exact GET.');
            self::check($row['status'] === $expectedStatus && $row['review_reason'] === $expectedReason
                && $row['reconcile_after'] === null, 'Missed terminal event lost its review outcome: ' . $status . '/' . $expectedReason);
            self::check(Donation::find(51)->status->isPending() && GivewpSettlementFixture::$writes === 0
                && GivewpSettlementFixture::$notes === [] && EventStore::projection(1, 'paid') === null
                && Reconciler::run(1)['checked'] === 0, 'Terminal review projected payment or remained scheduled.');
        }

        echo "PASS due exact GET records terminal funding or late payment and leaves empty final invoices resolved\n";
    }

    public static function testFinalPaidTrustsServerTolerance(): void
    {
        foreach ([
            'tolerance' => ['paid', '10', '9.95', '0.05'],
            'tolerance_over' => ['paid_over', '10', '9.95', '0.05'],
            'near' => ['paid', '1.000000000000000000000001', '1.000000000000000000000001', '0'],
        ] as $case => [$status, $expected, $paid, $remaining]) {
            GivewpSettlementFixture::reset();
            GivewpSettlementFixture::$invoice['status'] = $status;
            GivewpSettlementFixture::$invoice['payment']['expected'] = $expected;
            GivewpSettlementFixture::$invoice['payment']['paid'] = $paid;
            GivewpSettlementFixture::$invoice['payment']['remaining'] = $remaining;

            $run = Reconciler::run(1);
            $row = AttemptStore::byId(1);
            self::check($run === ['checked' => 1, 'busy' => 0, 'errors' => 0], 'The final paid invoice was not reconciled: ' . $case);
            self::check($row['status'] === 'verified_paid' && $row['review_reason'] === null
                && Donation::find(51)->status->isComplete() && EventStore::projection(1, 'paid')['stage'] === 'done',
                'A final paid invoice was held for review instead of completing the donation: ' . $case);
            self::check(GivewpSettlementFixture::$writes === 1 && count(GivewpSettlementFixture::$notes) === 1, 'The paid projection did not run once: ' . $case);
        }

        echo "PASS final paid and paid_over complete the donation within the server tolerance and with 24 NEAR decimals\n";
    }

    public static function testUnsettledPaidEvidenceStaysPending(): void
    {
        foreach ([
            'late' => ['paid', true, time()],
            'not_final' => ['underpaid_waiting', false, null],
            'final_flag_missing' => ['paid', false, null],
        ] as $case => [$status, $final, $lateAt]) {
            GivewpSettlementFixture::reset();
            GivewpSettlementFixture::$invoice['status'] = $status;
            GivewpSettlementFixture::$invoice['is_final'] = $final;
            GivewpSettlementFixture::$invoice['paid_late_at'] = $lateAt;
            GivewpSettlementFixture::$invoice['payment']['expected'] = '10';
            GivewpSettlementFixture::$invoice['payment']['paid'] = '9.95';
            GivewpSettlementFixture::$invoice['payment']['remaining'] = '0.05';

            Reconciler::run(1);
            self::check(AttemptStore::byId(1)['status'] !== 'verified_paid' && Donation::find(51)->status->isPending()
                && GivewpSettlementFixture::$writes === 0 && EventStore::projection(1, 'paid') === null,
                'Late or unfinished evidence completed the donation: ' . $case);
        }

        echo "PASS late payment and unfinished invoices with partial funds never complete the donation\n";
    }

    public static function testCreatingSteppedBackoffAndTimeout(): void
    {
        foreach ([
            [100, 60],
            [700, 120],
            [2000, 300],
            [8000, 900],
            [30000, 3600],
        ] as [$age, $expectedDelay]) {
            GivewpSettlementFixture::reset(33, true);
            GivewpSettlementFixture::$listItems = [];
            $now = time();
            $GLOBALS['wpdb']->attempts[1]['created_at'] = $now - $age;
            $GLOBALS['wpdb']->attempts[1]['reconcile_after'] = $now - 1;

            $run = Reconciler::run(1);
            $row = AttemptStore::byId(1);
            $delta = (int) $row['reconcile_after'] - $now;
            self::check($run === ['checked' => 1, 'busy' => 0, 'errors' => 0], 'Backoff poll failed for age ' . $age);
            self::check($row['status'] === 'creating' && $delta >= $expectedDelay && $delta <= $expectedDelay + 5,
                'Unexpected stepped backoff for age ' . $age . ': got delta ' . $delta . ', expected ' . $expectedDelay);
        }

        // At >= 24h (86400s), escalate to review (creating_timeout) and stop polling.
        foreach ([false, true] as $apiFail) {
            GivewpSettlementFixture::reset(33, true);
            GivewpSettlementFixture::$listItems = [];
            GivewpSettlementFixture::$listFail = $apiFail;
            $now = time();
            $GLOBALS['wpdb']->attempts[1]['created_at'] = $now - 86400;
            $GLOBALS['wpdb']->attempts[1]['reconcile_after'] = $now - 1;

            $run = Reconciler::run(1);
            $row = AttemptStore::byId(1);
            self::check($run['checked'] === 1 && $run['errors'] === ($apiFail ? 1 : 0), '24h creating poll did not run cleanly.');
            self::check($row['status'] === 'review' && $row['review_reason'] === 'creating_timeout'
                && $row['reconcile_after'] === null,
                '24h creating attempt did not escalate to review/creating_timeout with reconcile_after=null.');
            self::check(Reconciler::run(1)['checked'] === 0, 'Escalated creating_timeout attempt remained scheduled.');
        }

        echo "PASS Fix 8 creating attempts use stepped backoff and escalate to review/creating_timeout at 24h\n";
    }

    private static function check(bool $condition, string $failure): void
    {
        GivewpWebhook::check($condition, $failure);
    }
}

loadGivewpSettlementFixture($argv);
GivewpReconcile::testCrashWindows();
GivewpReconcile::testDisabledConnectionBlocksSettlement();
GivewpReconcile::testEnvironmentSwitchBlocksSettlement();
GivewpReconcile::testMissedTerminalPaymentNeedsReview();
GivewpReconcile::testFinalPaidTrustsServerTolerance();
GivewpReconcile::testUnsettledPaidEvidenceStaysPending();
GivewpReconcile::testCreatingSteppedBackoffAndTimeout();
