<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/ConsultationCheckout.php';

use Onitok\Channel\BookingCheckout;
use Onitok\Channel\ConsultationCheckout;

const NOW = 1_800_000_000;
const SECRET = 'fictional-callback-secret-0123456789abcdef';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

/** The message of the refusal, or null when the call was accepted. */
function refusal(callable $call): ?string
{
    try {
        $call();
    } catch (\InvalidArgumentException $error) {
        return $error->getMessage();
    }
    return null;
}

function agreement(array $changes = []): array
{
    return ['DEMO-CLINIC' => array_replace(['operator' => 'DEMO-PSP', 'valid_until' => NOW + 86400, 'revoked' => false], $changes)];
}

function clinic(?PDO $db = null, array $changes = []): ConsultationCheckout
{
    return new ConsultationCheckout($db ?? new PDO('sqlite::memory:'), SECRET, agreement($changes));
}

function order(array $changes = []): array
{
    return array_replace([
        'offer_id' => 'DEMO-OFFER', 'provider' => 'DEMO-CLINIC', 'amount_minor' => 20000, 'currency' => 'PLN',
        'slot_expires' => NOW + 600, 'slot_held' => true, 'choice_confirmed' => true,
        'notice_accepted' => ConsultationCheckout::NOTICE_VERSION,
    ], $changes);
}

function operator(string $status, array $changes = []): callable
{
    return static fn(string $id): array => array_replace([
        'checkout_id' => $id, 'payment_id' => 'DEMO-PAY', 'status' => $status, 'amount_minor' => 20000, 'currency' => 'PLN',
        'payee' => 'DEMO-CLINIC', 'operator' => 'DEMO-PSP', 'refunded_minor' => $status === 'REFUNDED' ? 20000 : 0,
    ], $changes);
}

$cases = [];
$cases['payment gives no medical right'] = function (): void {
    $clinic = clinic();
    $open = $clinic->open(order(), NOW);
    check($open['can_pay'] && $open['payee'] === 'DEMO-CLINIC' && $open['operator'] === 'DEMO-PSP', 'payee and operator are shown');
    $paid = $clinic->reconcile($open['checkout_id'], operator('PAID'), NOW);
    check($paid['state'] === 'PAID', 'paid');
    foreach ([$open, $paid] as $view) {
        check($view['medical_decision_authority'] === false && $view['prescription_issue_authority'] === false, 'no authority');
    }
    $proof = $clinic->evidence($open['checkout_id']);
    check($proof['action'] === 'PAID', 'money evidence');
    check(array_keys($proof['evidence']) === ['offer_id', 'provider', 'ref', 'verified', 'amount_minor', 'currency', 'api_confirmed'], 'evidence is about money only');
};
$cases['no health data in or out'] = function (): void {
    foreach (['specialty', 'reason', 'prescription', 'medicine', 'description', 'pesel', 'blik_code'] as $field) {
        $message = refusal(fn() => clinic()->open(order() + [$field => 'poufne'], NOW));
        check($message === 'unexpected order fields', 'refused without repeating the field: ' . $field);
    }
    $clinic = clinic();
    $open = $clinic->open(order(), NOW);
    $out = mb_strtolower(json_encode([
        $open, $clinic->reconcile($open['checkout_id'], operator('PAID', ['note' => 'psychiatra']), NOW),
        $clinic->evidence($open['checkout_id']), BookingCheckout::MESSAGE, ConsultationCheckout::DESCRIPTION,
    ], JSON_UNESCAPED_UNICODE));
    $out = str_replace(['medical_decision_authority', 'prescription_issue_authority'], '', $out);
    foreach (['recept', 'lekarz', 'psych', 'konsult', 'leczen', 'medyc', 'prescr', 'medic'] as $word) {
        check(!str_contains($out, $word), 'neutral text, found: ' . $word);
    }
    check($open['description'] === 'Rezerwacja terminu', 'one neutral description');
};
$cases['notice before payment'] = function (): void {
    check(str_contains(ConsultationCheckout::NOTICE, 'nie oznacza wystawienia recepty'), 'no promise of a prescription');
    foreach ([true, '', 'consultation-notice/v0', null] as $value) {
        check(refusal(fn() => clinic()->open(order(['notice_accepted' => $value]), NOW)) !== null, 'notice not accepted');
    }
};
$cases['agreed payee and operator'] = function (): void {
    foreach ([['revoked' => true], ['valid_until' => NOW]] as $changes) {
        check(refusal(fn() => clinic(null, $changes)->open(order(), NOW)) === 'no valid agreement with this payee', 'no agreement');
    }
    foreach (['DEMO-OTHER', null, 5] as $provider) {
        check(refusal(fn() => clinic()->open(order(['provider' => $provider]), NOW)) !== null, 'unknown payee');
    }
    foreach ([['operator' => 'DEMO-OTHER'], ['operator' => null], ['payee' => 'DEMO-OTHER'], ['amount_minor' => 1]] as $changes) {
        $clinic = clinic();
        $id = $clinic->open(order(), NOW)['checkout_id'];
        check($clinic->reconcile($id, operator('PAID', $changes), NOW)['state'] === 'MISMATCH', 'mismatch ' . json_encode($changes));
        check($clinic->evidence($id) === null, 'no evidence');
    }
    foreach ([['operator' => 'real'], ['revoked' => 0], ['valid_until' => '1'], ['extra' => 1]] as $changes) {
        check(refusal(fn() => clinic(null, $changes)) === 'invalid payee agreement', 'invalid agreement');
    }
};
$cases['agreement ends while a payment is open'] = function (): void {
    $db = new PDO('sqlite::memory:');
    $id = clinic($db)->open(order(), NOW)['checkout_id'];
    foreach ([['revoked' => true], ['operator' => 'DEMO-NEW']] as $changes) {
        check(!clinic($db, $changes)->observe($id, NOW)['can_pay'], 'no new charge');
    }
    check(clinic($db, ['revoked' => true])->reconcile($id, operator('PAID'), NOW)['state'] === 'PAID', 'money already sent is still seen');
};
$cases['refund reasons are organisational'] = function (): void {
    $clinic = clinic();
    $id = $clinic->open(order(), NOW)['checkout_id'];
    check(refusal(fn() => $clinic->requestRefund($id, 'PATIENT_CANCELLED', 'DEMO-STAFF', NOW)) !== null, 'nothing paid yet');
    $clinic->reconcile($id, operator('PAID'), NOW);
    foreach (['PRESCRIPTION_DECLINED', 'pacjent chory', ''] as $reason) {
        check(refusal(fn() => $clinic->requestRefund($id, $reason, 'DEMO-STAFF', NOW)) === 'unknown refund reason', 'not a reason');
    }
    check(refusal(fn() => $clinic->requestRefund($id, 'LATE_PAYMENT', 'DEMO-STAFF', NOW)) !== null, 'it was not late');
    check($clinic->observe($id, NOW)['state'] === 'PAID', 'refused requests change nothing');
    $first = $clinic->requestRefund($id, 'CLINIC_CANCELLED', 'DEMO-STAFF', NOW);
    check($first === $clinic->requestRefund($id, 'PATIENT_CANCELLED', 'DEMO-OTHER', NOW), 'one refund, first reason stays');
    check($clinic->reconcile($id, operator('REFUNDED'), NOW)['state'] === 'REFUNDED', 'refunded after readback');
};
$cases['late payment'] = function (): void {
    $clinic = clinic();
    $id = $clinic->open(order(), NOW)['checkout_id'];
    check($clinic->reconcile($id, operator('PAID'), NOW + 700)['state'] === 'REFUND_DUE', 'late');
    $first = $clinic->requestRefund($id, 'LATE_PAYMENT', 'DEMO-STAFF', NOW + 700);
    check($first === $clinic->requestRefund($id, 'LATE_PAYMENT', 'DEMO-STAFF', NOW + 701), 'repeatable');
};
$cases['callback, silence and other checkouts'] = function (): void {
    $db = new PDO('sqlite::memory:');
    $clinic = clinic($db);
    $id = $clinic->open(order(), NOW)['checkout_id'];
    check($clinic->reconcile($id, static fn() => null, NOW)['state'] === 'UNKNOWN', 'no answer');
    $raw = json_encode(['event_id' => 'DEMO-EVENT', 'checkout_id' => $id]);
    check(refusal(fn() => $clinic->callback($raw, (string)NOW, 'forged', operator('PAID'), NOW)) !== null, 'forged callback');
    $sign = BookingCheckout::sign((string)NOW, $raw, SECRET);
    check($clinic->callback($raw, (string)NOW, $sign, operator('PAID'), NOW)['state'] === 'PAID', 'signed callback');
    $plain = (new BookingCheckout($db, SECRET))->open([
        'offer_id' => 'DEMO-HAIR', 'provider' => 'DEMO-SALON', 'amount_minor' => 100, 'currency' => 'PLN', 'description' => 'Test',
        'slot_expires' => NOW + 600, 'slot_held' => true, 'choice_confirmed' => true,
    ], NOW)['checkout_id'];
    foreach ([$plain, 'DEMO-NONE'] as $other) {
        check(refusal(fn() => $clinic->observe($other, NOW)) === 'unknown consultation payment', 'other payments stay apart');
        check(refusal(fn() => $clinic->reconcile($other, operator('PAID'), NOW)) !== null, 'and cannot be reconciled here');
    }
    $raw = json_encode(['event_id' => 'DEMO-EVENT-2', 'checkout_id' => $plain]);
    $sign = BookingCheckout::sign((string)NOW, $raw, SECRET);
    check(refusal(fn() => $clinic->callback($raw, (string)NOW, $sign, operator('PAID'), NOW)) !== null, 'nor by a callback');
    check((new BookingCheckout($db, SECRET))->observe($plain, NOW)['state'] === 'PENDING', 'and it did not change');
};

foreach ($cases as $name => $case) {
    $case();
    echo "ok {$name}\n";
}
echo 'PASS consultation checkout (FBB-22), ' . count($cases) . " groups\n";
