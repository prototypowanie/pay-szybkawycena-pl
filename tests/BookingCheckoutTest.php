<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/BookingCheckout.php';

use Onitok\Channel\BookingCheckout;

const NOW = 1_800_000_000;
const SECRET = 'fictional-callback-secret-0123456789abcdef';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

function refused(callable $call): bool
{
    try {
        $call();
    } catch (\InvalidArgumentException) {
        return true;
    }
    return false;
}

function shop(string $path = ':memory:'): BookingCheckout
{
    return new BookingCheckout(new PDO('sqlite:' . $path), SECRET);
}

function order(array $changes = []): array
{
    return array_replace([
        'offer_id' => 'DEMO-OFFER', 'provider' => 'DEMO-SALON', 'amount_minor' => 11000, 'currency' => 'PLN',
        'description' => 'Rezerwacja DEMO', 'slot_expires' => NOW + 600, 'slot_held' => true, 'choice_confirmed' => true,
    ], $changes);
}

/** The sandbox operator: a fixed answer that counts how often it was asked. */
function operator(string $status, array $changes = [], ?int &$asked = null): callable
{
    return function (string $id) use ($status, $changes, &$asked): array {
        $asked = ($asked ?? 0) + 1;
        return array_replace([
            'checkout_id' => $id, 'payment_id' => 'DEMO-PAY', 'status' => $status, 'amount_minor' => 11000,
            'currency' => 'PLN', 'payee' => 'DEMO-SALON', 'refunded_minor' => $status === 'REFUNDED' ? 11000 : 0,
        ], $changes);
    };
}

function notify(BookingCheckout $shop, string $id, callable $operator, int $now = NOW, string $event = 'DEMO-EVENT'): array
{
    $raw = json_encode(['event_id' => $event, 'checkout_id' => $id]);
    return $shop->callback($raw, (string)$now, BookingCheckout::sign((string)$now, $raw, SECRET), $operator, $now);
}

$silent = static fn(string $id): ?array => null;
$cases = [];

$cases['01 success'] = function (): void {
    $shop = shop();
    $open = $shop->open(order(), NOW);
    check($open['state'] === 'PENDING' && $open['can_pay'], 'a held slot can be paid');
    check($shop->evidence($open['checkout_id']) === null, 'opening is not evidence');
    check(notify($shop, $open['checkout_id'], operator('PAID'))['state'] === 'PAID', 'paid after readback');
    $proof = $shop->evidence($open['checkout_id']);
    check($proof['action'] === 'PAID' && $proof['evidence']['amount_minor'] === 11000, 'evidence for the reservation');
    check(!$shop->observe($open['checkout_id'], NOW)['can_pay'], 'a paid checkout cannot be paid again');
};
$cases['02 declined'] = function (): void {
    $shop = shop();
    $id = $shop->open(order(), NOW)['checkout_id'];
    check(notify($shop, $id, operator('FAILED'))['state'] === 'DECLINED', 'declined');
    check($shop->evidence($id)['action'] === 'FAILED', 'failure evidence');
    check(refused(fn() => $shop->requestRefund($id, 'DEMO-STAFF', NOW)), 'nothing to refund');
};
$cases['03 cancelled by the customer'] = function (): void {
    $shop = shop();
    $id = $shop->open(order(), NOW)['checkout_id'];
    check(notify($shop, $id, operator('CANCELLED'))['state'] === 'DECLINED', 'cancelled');
};
$cases['04 expired slot'] = function (): void {
    $shop = shop();
    $id = $shop->open(order(), NOW)['checkout_id'];
    $late = $shop->observe($id, NOW + 600);
    check($late['state'] === 'EXPIRED' && !$late['can_pay'], 'no charge after expiry');
    check($shop->open(order(), NOW + 601)['state'] === 'EXPIRED', 'opening again does not revive it');
    check(refused(fn() => $shop->open(order(['offer_id' => 'DEMO-NEW']), NOW + 600)), 'no new charge for an expired slot');
};
$cases['05 duplicate order and callback'] = function (): void {
    $shop = shop();
    $id = $shop->open(order(), NOW)['checkout_id'];
    check($shop->open(order(), NOW)['checkout_id'] === $id, 'one checkout for one offer');
    check(refused(fn() => $shop->open(order(['amount_minor' => 1]), NOW)), 'another price is a conflict');
    $asked = 0;
    $operator = operator('PAID', [], $asked);
    notify($shop, $id, $operator);
    check(notify($shop, $id, $operator)['state'] === 'PAID' && $asked === 1, 'a repeated callback changes nothing');
    $other = $shop->open(order(['offer_id' => 'DEMO-OTHER']), NOW)['checkout_id'];
    check(refused(fn() => notify($shop, $other, $operator)), 'one event id cannot name two checkouts');
    check($shop->reconcile($other, operator('PAID'), NOW)['state'] === 'MISMATCH', 'one payment cannot pay twice');
};
$cases['06 payment after expiry'] = function (): void {
    $shop = shop();
    $id = $shop->open(order(), NOW)['checkout_id'];
    $shop->observe($id, NOW + 600);
    check(notify($shop, $id, operator('PAID'), NOW + 700)['state'] === 'REFUND_DUE', 'late money is to be refunded');
};
$cases['07 wrong amount, currency, payee or checkout'] = function (): void {
    $wrong = [
        ['amount_minor' => 10999], ['amount_minor' => '11000'], ['amount_minor' => 11000.0], ['currency' => 'EUR'],
        ['payee' => 'DEMO-OTHER'], ['checkout_id' => 'DEMO-OTHER'], ['payment_id' => null], ['refunded_minor' => 1],
        ['refunded_minor' => null],
    ];
    foreach ($wrong as $changes) {
        $shop = shop();
        $id = $shop->open(order(), NOW)['checkout_id'];
        check(notify($shop, $id, operator('PAID', $changes))['state'] === 'MISMATCH', 'mismatch: ' . json_encode($changes));
        check($shop->evidence($id) === null, 'a mismatch is not evidence');
        check($shop->reconcile($id, operator('PAID'), NOW)['state'] === 'MISMATCH', 'only a person ends a mismatch');
    }
};
$cases['08 refund'] = function (): void {
    $shop = shop();
    $id = $shop->open(order(), NOW)['checkout_id'];
    notify($shop, $id, operator('PAID'));
    $first = $shop->requestRefund($id, 'DEMO-STAFF', NOW);
    check($first === $shop->requestRefund($id, 'DEMO-SOMEONE', NOW), 'one refund request with one key');
    check($shop->observe($id, NOW)['state'] === 'REFUND_REQUESTED' && $shop->evidence($id) === null, 'a request is not a refund');
    check($shop->reconcile($id, operator('PAID'), NOW)['state'] === 'REFUND_REQUESTED', 'not refunded yet');
    check($shop->reconcile($id, operator('REFUNDED'), NOW)['state'] === 'REFUNDED', 'refunded after readback');
    check($shop->evidence($id)['action'] === 'REFUND', 'refund evidence');
    check($shop->reconcile($id, operator('PAID'), NOW)['state'] === 'REFUNDED', 'an old answer does not undo it');
    check(refused(fn() => $shop->requestRefund($id, 'DEMO-STAFF', NOW)), 'no second refund');
};
$cases['09 partial refund'] = function (): void {
    $shop = shop();
    $id = $shop->open(order(), NOW)['checkout_id'];
    notify($shop, $id, operator('PAID'));
    check($shop->reconcile($id, operator('REFUNDED', ['refunded_minor' => 5000]), NOW)['state'] === 'MISMATCH', 'partial refund');
};
$cases['10 no answer from the operator'] = function () use ($silent): void {
    $shop = shop();
    $id = $shop->open(order(), NOW)['checkout_id'];
    $lost = notify($shop, $id, $silent);
    check($lost['state'] === 'UNKNOWN' && !$lost['can_pay'], 'unknown, and no second charge');
    check($shop->evidence($id) === null, 'unknown is not evidence');
    $broken = static fn(string $id): array => throw new RuntimeException('timeout');
    check($shop->reconcile($id, $broken, NOW)['state'] === 'UNKNOWN', 'an exception is no answer');
    check($shop->reconcile($id, operator('SUCCESS?'), NOW)['state'] === 'UNKNOWN', 'an unknown status is no answer');
    check(notify($shop, $id, operator('PAID'))['state'] === 'PAID', 'the same callback can be repeated');
    check($shop->reconcile($id, $silent, NOW)['state'] === 'PAID', 'silence does not undo a payment');
};
$cases['11 forged or old callback'] = function (): void {
    $shop = shop();
    $id = $shop->open(order(), NOW)['checkout_id'];
    $asked = 0;
    $operator = operator('PAID', [], $asked);
    $raw = json_encode(['event_id' => 'DEMO-EVENT', 'checkout_id' => $id]);
    $good = BookingCheckout::sign((string)NOW, $raw, SECRET);
    $try = static fn(string $body, string $time, string $sign, int $now = NOW) => refused(
        fn() => $shop->callback($body, $time, $sign, $operator, $now)
    );
    check($try($raw, (string)NOW, ''), 'no signature');
    check($try($raw . ' ', (string)NOW, $good), 'changed body');
    check($try($raw, (string)(NOW + 1), $good), 'changed time');
    check($try($raw, (string)NOW, $good, NOW + 301), 'replayed later');
    foreach (['[]', 'null', '{', json_encode(['event_id' => 'DEMO-E', 'checkout_id' => $id, 'status' => 'PAID'])] as $body) {
        check($try($body, (string)NOW, BookingCheckout::sign((string)NOW, $body, SECRET)), 'signed but wrong: ' . $body);
    }
    check($asked === 0 && $shop->observe($id, NOW)['state'] === 'PENDING', 'nothing happened');
};
$cases['12 restart and contradictory answers'] = function (): void {
    $path = tempnam(sys_get_temp_dir(), 'checkout');
    try {
        $id = shop($path)->open(order(), NOW)['checkout_id'];
        notify(shop($path), $id, operator('PAID'));
        $shop = shop($path);
        check($shop->observe($id, NOW + 9999)['state'] === 'PAID', 'a payment survives a restart and the expiry');
        check($shop->reconcile($id, operator('PENDING'), NOW)['state'] === 'PAID', 'an older answer changes nothing');
        check($shop->reconcile($id, operator('FAILED'), NOW)['state'] === 'MISMATCH', 'paid and failed is for a person');
    } finally {
        unlink($path);
    }
    $shop = shop();
    $id = $shop->open(order(), NOW)['checkout_id'];
    $shop->reconcile($id, operator('FAILED'), NOW);
    check($shop->reconcile($id, operator('PAID'), NOW)['state'] === 'REFUND_DUE', 'money after a refusal does not book');
};
$cases['no BLIK code anywhere'] = function (): void {
    foreach (['123456', '123 456', 'kod 12-34-56.', '1 2 3 4 5 6'] as $text) {
        check(BookingCheckout::looksLikeCode($text), 'code: ' . $text);
        check(refused(fn() => shop()->open(order(['description' => $text]), NOW)), 'code in a description');
    }
    foreach (['Rezerwacja 12345', '1234567', '11:00-12:00', BookingCheckout::MESSAGE] as $text) {
        check(!BookingCheckout::looksLikeCode($text), 'not a code: ' . $text);
    }
    check(refused(fn() => shop()->open(order() + ['blik_code' => '123456'], NOW)), 'there is no field for a code');
    check(preg_match('/\d|https?:/', BookingCheckout::MESSAGE) === 0, 'the message has no link or number');
};
$cases['invalid orders'] = function (): void {
    $wrong = [
        ['offer_id' => 'real-1'], ['provider' => "DEMO-A\n"], ['amount_minor' => 0], ['amount_minor' => 110.0], ['currency' => 'EUR'],
        ['description' => ' '], ['description' => "a\nb"], ['description' => str_repeat('a', 81)], ['slot_held' => 1],
        ['choice_confirmed' => false], ['slot_expires' => '9999999999'],
    ];
    foreach ($wrong as $changes) {
        check(refused(fn() => shop()->open(order($changes), NOW)), 'invalid: ' . json_encode($changes));
    }
    check(refused(fn() => new BookingCheckout(new PDO('sqlite::memory:'), 'short')), 'short secret');
    check(refused(fn() => shop()->observe('DEMO-NONE', NOW)), 'unknown checkout');
};

foreach ($cases as $name => $case) {
    $case();
    echo "ok {$name}\n";
}
echo 'PASS booking checkout (FBB-10), ' . count($cases) . " groups\n";
