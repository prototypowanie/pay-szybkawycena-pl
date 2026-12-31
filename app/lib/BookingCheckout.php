<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\Channel;

/**
 * Offline model of a hosted BLIK checkout for one booking (Booking Bridge FBB-10).
 *
 * The customer types the BLIK code only on the page of the payment operator. This class has
 * no field for a code and refuses one. A redirect, a message or the body of a callback never
 * means "paid": the state follows only from reading the payment back from the operator's
 * API, and amount, currency, payee and checkout must match.
 *
 * It opens no connection. The caller passes `$readback`, a function that takes a checkout id
 * and returns
 *   {checkout_id, payment_id, status, amount_minor, currency, payee, refunded_minor}
 * or null when the operator gave no answer. Only synthetic DEMO identifiers are accepted.
 *
 * PENDING -> PAID | DECLINED | EXPIRED; UNKNOWN when the operator does not answer;
 * REFUND_DUE for money that came too late or for a cancelled booking -> REFUND_REQUESTED
 * -> REFUNDED; MISMATCH stops everything until a person looks at it.
 */
final class BookingCheckout
{
    public const PRODUCTION_GATE = 'HOLD';
    public const CALLBACK_WINDOW_SECONDS = 300;
    /** The only text for a message. It has no link, amount, service or code. */
    public const MESSAGE = 'Płatność możesz zrobić na znanej Ci stronie rezerwacji. '
        . 'Nigdy nie prosimy o kod BLIK w wiadomości ani w rozmowie.';

    private const ORDER_FIELDS = [
        'amount_minor', 'choice_confirmed', 'currency', 'description', 'offer_id', 'provider', 'slot_expires', 'slot_held',
    ];
    private const CALLBACK_FIELDS = ['checkout_id', 'event_id'];

    public function __construct(private \PDO $db, private string $callbackSecret)
    {
        if (strlen($callbackSecret) < 32) {
            throw new \InvalidArgumentException('callback secret is too short');
        }
        $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $db->exec('PRAGMA busy_timeout = 5000');
        $db->exec('CREATE TABLE IF NOT EXISTS checkouts (
            checkout_id TEXT PRIMARY KEY, offer_id TEXT UNIQUE NOT NULL, provider TEXT NOT NULL,
            amount_minor INTEGER NOT NULL, currency TEXT NOT NULL, description TEXT NOT NULL,
            slot_expires INTEGER NOT NULL, state TEXT NOT NULL, payment_id TEXT UNIQUE,
            refund_by TEXT, updated INTEGER NOT NULL)');
        $db->exec('CREATE TABLE IF NOT EXISTS callbacks (event_id TEXT PRIMARY KEY, body_sha256 TEXT NOT NULL)');
    }

    /** True for text that may contain a BLIK code: six digits, also written with spaces or dashes. */
    public static function looksLikeCode(string $text): bool
    {
        return preg_match('/(?<!\d)\d(?:[\s.-]?\d){5}(?!\d)/u', $text) !== 0;
    }

    /**
     * Prepare one checkout for a held slot. Repeating the same order returns the same checkout.
     *
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    public function open(array $order, int $now): array
    {
        $fields = array_keys($order);
        sort($fields);
        if ($fields !== self::ORDER_FIELDS) {
            throw new \InvalidArgumentException('unexpected order fields');
        }
        self::identifier($order['offer_id']);
        self::identifier($order['provider']);
        if ($order['choice_confirmed'] !== true || $order['slot_held'] !== true) {
            throw new \InvalidArgumentException('a confirmed choice and a held slot are required');
        }
        if (!is_int($order['amount_minor']) || $order['amount_minor'] < 1 || $order['currency'] !== 'PLN') {
            throw new \InvalidArgumentException('invalid amount or currency');
        }
        $text = $order['description'];
        if (!is_string($text) || preg_match('/^[^\p{C}]{1,80}$/u', $text) !== 1 || trim($text) === '' || self::looksLikeCode($text)) {
            throw new \InvalidArgumentException('invalid description');
        }
        if (!is_int($order['slot_expires'])) {
            throw new \InvalidArgumentException('invalid expiry');
        }
        return $this->locked(function () use ($order, $now): array {
            $find = $this->db->prepare('SELECT * FROM checkouts WHERE offer_id = ?');
            $find->execute([$order['offer_id']]);
            $row = $find->fetch();
            if ($row !== false) {
                foreach (['provider', 'amount_minor', 'currency', 'description', 'slot_expires'] as $name) {
                    if ($row[$name] !== $order[$name]) {
                        throw new \InvalidArgumentException('this offer already has a different checkout');
                    }
                }
                return $this->view($this->expired($row, $now));
            }
            if ($now >= $order['slot_expires']) {
                throw new \InvalidArgumentException('the slot has expired, no new charge');
            }
            $id = 'DEMO-' . bin2hex(random_bytes(12));
            $this->db->prepare('INSERT INTO checkouts VALUES (?,?,?,?,?,?,?,?,NULL,NULL,?)')->execute([
                $id, $order['offer_id'], $order['provider'], $order['amount_minor'], $order['currency'],
                $order['description'], $order['slot_expires'], 'PENDING', $now,
            ]);
            return $this->view($this->row($id));
        });
    }

    /** Signature of a callback, also used by the sandbox operator in the tests. */
    public static function sign(string $timestamp, string $raw, string $secret): string
    {
        return hash_hmac('sha256', $timestamp . '.' . $raw, $secret);
    }

    /**
     * An authentic callback only says "look now". Its body carries no payment status.
     *
     * @return array<string, mixed>
     */
    public function callback(string $raw, string $timestamp, string $signature, callable $readback, int $now): array
    {
        if (!hash_equals(self::sign($timestamp, $raw, $this->callbackSecret), $signature)) {
            throw new \InvalidArgumentException('invalid callback signature');
        }
        if (preg_match('/^\d{1,12}$/D', $timestamp) !== 1 || abs($now - (int)$timestamp) > self::CALLBACK_WINDOW_SECONDS) {
            throw new \InvalidArgumentException('callback outside the time window');
        }
        $body = strlen($raw) <= 4096 ? json_decode($raw, true, 4) : null;
        $fields = is_array($body) ? array_keys($body) : [];
        sort($fields);
        if ($fields !== self::CALLBACK_FIELDS) {
            throw new \InvalidArgumentException('unexpected callback fields');
        }
        self::identifier($body['event_id']);
        self::identifier($body['checkout_id']);
        $digest = hash('sha256', $raw);
        $find = $this->db->prepare('SELECT body_sha256 FROM callbacks WHERE event_id = ?');
        $find->execute([$body['event_id']]);
        $known = $find->fetchColumn();
        $find->closeCursor();
        if ($known !== false) {
            if ($known !== $digest) {
                throw new \InvalidArgumentException('callback identity collision');
            }
            return $this->view($this->row($body['checkout_id']));
        }
        $result = $this->reconcile($body['checkout_id'], $readback, $now);
        if ($result['answered']) {
            // Without an answer the event stays open, so the operator can repeat it.
            $this->db->prepare('INSERT OR IGNORE INTO callbacks VALUES (?,?)')->execute([$body['event_id'], $digest]);
        }
        return $result;
    }

    /**
     * Read the payment back and apply it. Safe to repeat; it never starts a charge.
     *
     * @return array<string, mixed>
     */
    public function reconcile(string $checkoutId, callable $readback, int $now): array
    {
        $this->row($checkoutId);
        try {
            $payment = $readback($checkoutId); // outside the transaction: it may be slow
        } catch (\Throwable) {
            $payment = null;
        }
        $answered = is_array($payment)
            && in_array($payment['status'] ?? null, ['PENDING', 'PAID', 'FAILED', 'CANCELLED', 'REFUNDED'], true);
        return $this->locked(function () use ($checkoutId, $payment, $answered, $now): array {
            $row = $this->expired($this->row($checkoutId), $now);
            $state = $answered
                ? $this->next($row, $payment, $now)
                : (in_array($row['state'], ['PENDING', 'EXPIRED'], true) ? 'UNKNOWN' : $row['state']);
            $id = $answered && $state !== 'MISMATCH' ? $payment['payment_id'] : $row['payment_id'];
            return $this->view($this->save($row, $state, $id, $now)) + ['answered' => $answered];
        });
    }

    /** @param array<string, mixed> $row @param array<string, mixed> $payment */
    private function next(array $row, array $payment, int $now): string
    {
        $state = $row['state'];
        if ($state === 'MISMATCH') {
            return $state;
        }
        $id = $payment['payment_id'] ?? null;
        if (
            !is_string($id) || preg_match('/^DEMO-[A-Za-z0-9_-]{1,48}$/D', $id) !== 1
            || ($row['payment_id'] !== null && $row['payment_id'] !== $id)
            || ($payment['checkout_id'] ?? null) !== $row['checkout_id']
            || ($payment['amount_minor'] ?? null) !== $row['amount_minor']
            || ($payment['currency'] ?? null) !== $row['currency']
            || ($payment['payee'] ?? null) !== $row['provider']
            || $this->usedElsewhere($id, $row['checkout_id'])
        ) {
            return 'MISMATCH';
        }
        $hasMoney = in_array($state, ['PAID', 'REFUND_DUE', 'REFUND_REQUESTED'], true);
        $refunded = $payment['refunded_minor'] ?? null;
        switch ($payment['status']) {
            case 'REFUNDED':
                return $refunded === $row['amount_minor'] ? 'REFUNDED' : 'MISMATCH';
            case 'PAID':
                if ($refunded !== 0) {
                    return 'MISMATCH'; // a partial refund is a decision for a person
                }
                if ($hasMoney || $state === 'REFUNDED') {
                    return $state; // a repeated or older answer
                }
                return $state === 'DECLINED' || $now >= $row['slot_expires'] ? 'REFUND_DUE' : 'PAID';
            case 'PENDING':
                // An older answer never takes back a result. A pending payment for an
                // expired slot can still succeed, so it stays open.
                if ($state === 'UNKNOWN' && $now < $row['slot_expires']) {
                    return 'PENDING';
                }
                return $state;
            default: // FAILED, CANCELLED
                if ($hasMoney) {
                    return 'MISMATCH';
                }
                return $state === 'REFUNDED' ? $state : 'DECLINED';
        }
    }

    /**
     * Ask for a full refund once. The caller hands the request to the operator with its key;
     * the state becomes REFUNDED only after a readback.
     *
     * @return array<string, mixed>
     */
    public function requestRefund(string $checkoutId, string $approvedBy, int $now): array
    {
        self::identifier($approvedBy);
        return $this->locked(function () use ($checkoutId, $approvedBy, $now): array {
            $row = $this->row($checkoutId);
            if (!in_array($row['state'], ['PAID', 'REFUND_DUE', 'REFUND_REQUESTED'], true)) {
                throw new \InvalidArgumentException('there is no confirmed payment to refund');
            }
            if ($row['state'] !== 'REFUND_REQUESTED') {
                $this->db->prepare('UPDATE checkouts SET refund_by = ? WHERE checkout_id = ?')->execute([$approvedBy, $checkoutId]);
                $row = $this->save($row, 'REFUND_REQUESTED', $row['payment_id'], $now);
            }
            return [
                'idempotency_key' => 'refund-' . $checkoutId,
                'payment_id' => $row['payment_id'],
                'amount_minor' => $row['amount_minor'],
                'currency' => $row['currency'],
                'approved_by' => $row['refund_by'],
                'execution_authority' => false,
            ];
        });
    }

    /**
     * Evidence for the Fabless reservation model, or null while nothing is certain.
     *
     * @return array<string, mixed>|null
     */
    public function evidence(string $checkoutId): ?array
    {
        $row = $this->row($checkoutId);
        $action = ['PAID' => 'PAID', 'REFUND_DUE' => 'PAID', 'DECLINED' => 'FAILED', 'REFUNDED' => 'REFUND'][$row['state']] ?? null;
        if ($action === null) {
            return null;
        }
        return ['action' => $action, 'evidence' => [
            'offer_id' => $row['offer_id'],
            'provider' => $row['provider'],
            'ref' => $row['payment_id'] . '-' . $action,
            'verified' => true,
            'amount_minor' => $row['amount_minor'],
            'currency' => $row['currency'],
            'api_confirmed' => true,
        ]];
    }

    /** @return array<string, mixed> */
    public function observe(string $checkoutId, int $now): array
    {
        return $this->locked(fn(): array => $this->view($this->expired($this->row($checkoutId), $now)));
    }

    private static function identifier(mixed $value): void
    {
        if (!is_string($value) || preg_match('/^DEMO-[A-Za-z0-9_-]{1,48}$/D', $value) !== 1) {
            throw new \InvalidArgumentException('use a synthetic DEMO identifier');
        }
    }

    private function locked(callable $work): array
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $work();
            $this->db->exec('COMMIT');
            return $result;
        } catch (\Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    /** @return array<string, mixed> */
    private function row(string $checkoutId): array
    {
        $find = $this->db->prepare('SELECT * FROM checkouts WHERE checkout_id = ?');
        $find->execute([$checkoutId]);
        $row = $find->fetch();
        $find->closeCursor();
        if ($row === false) {
            throw new \InvalidArgumentException('unknown checkout');
        }
        return $row;
    }

    private function usedElsewhere(string $paymentId, string $checkoutId): bool
    {
        $find = $this->db->prepare('SELECT 1 FROM checkouts WHERE payment_id = ? AND checkout_id <> ?');
        $find->execute([$paymentId, $checkoutId]);
        return $find->fetchColumn() !== false;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function expired(array $row, int $now): array
    {
        return $row['state'] === 'PENDING' && $now >= $row['slot_expires']
            ? $this->save($row, 'EXPIRED', $row['payment_id'], $now)
            : $row;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function save(array $row, string $state, ?string $paymentId, int $now): array
    {
        if ($state !== $row['state'] || $paymentId !== $row['payment_id']) {
            $this->db->prepare('UPDATE checkouts SET state = ?, payment_id = ?, updated = ? WHERE checkout_id = ?')
                ->execute([$state, $paymentId, $now, $row['checkout_id']]);
        }
        return $this->row($row['checkout_id']);
    }

    /** What the operator page needs, and nothing that starts a charge by itself. */
    private function view(array $row): array
    {
        return [
            'checkout_id' => $row['checkout_id'],
            'offer_id' => $row['offer_id'],
            'payee' => $row['provider'],
            'amount_minor' => $row['amount_minor'],
            'currency' => $row['currency'],
            'description' => $row['description'],
            'slot_expires' => $row['slot_expires'],
            'state' => $row['state'],
            'can_pay' => $row['state'] === 'PENDING',
            'execution_authority' => false,
            'production_gate' => self::PRODUCTION_GATE,
        ];
    }
}
