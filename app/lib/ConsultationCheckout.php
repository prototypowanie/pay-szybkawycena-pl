<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\Channel;

require_once __DIR__ . '/BookingCheckout.php';

/**
 * Offline model of a payment for a consultation (Booking Bridge FBB-22).
 *
 * The payment buys the time of a consultation. It is independent of every medical decision:
 * there is no field for a specialty, a reason or a prescription, paying gives no right to a
 * prescription, and a refused prescription is not a ground for a refund here.
 *
 * Money can go only to a payee with a valid agreement, through the operator named in it. The
 * payment states come from BookingCheckout. Synthetic DEMO identifiers only.
 */
final class ConsultationCheckout
{
    /** The only text for the operator, the bank statement and a message: nothing about health. */
    public const DESCRIPTION = 'Rezerwacja terminu';
    /** Shown on the private page before the payment, never in a message. */
    public const NOTICE_VERSION = 'consultation-notice/v1';
    public const NOTICE = 'Płacisz za czas konsultacji. Zapłata nie oznacza wystawienia recepty ani innego dokumentu. '
        . 'O leczeniu decyduje wyłącznie specjalista.';
    public const REFUND_REASONS = ['CLINIC_CANCELLED', 'CONSULTATION_NOT_HELD', 'LATE_PAYMENT', 'PATIENT_CANCELLED'];

    private const ORDER_FIELDS = [
        'amount_minor', 'choice_confirmed', 'currency', 'notice_accepted', 'offer_id', 'provider', 'slot_expires', 'slot_held',
    ];

    private BookingCheckout $payments;

    /** @param array<string, array{operator: string, valid_until: int, revoked: bool}> $agreements by provider */
    public function __construct(private \PDO $db, private string $callbackSecret, private array $agreements)
    {
        foreach ($agreements as $provider => $agreement) {
            $fields = array_keys($agreement);
            sort($fields);
            if (
                $fields !== ['operator', 'revoked', 'valid_until']
                || !self::isDemo($provider) || !self::isDemo($agreement['operator'])
                || !is_int($agreement['valid_until']) || !is_bool($agreement['revoked'])
            ) {
                throw new \InvalidArgumentException('invalid payee agreement');
            }
        }
        $this->payments = new BookingCheckout($db, $callbackSecret);
        $db->exec('CREATE TABLE IF NOT EXISTS consultations (
            checkout_id TEXT PRIMARY KEY, operator TEXT NOT NULL, refund_reason TEXT)');
    }

    /**
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    public function open(array $order, int $now): array
    {
        $fields = array_keys($order);
        sort($fields);
        if ($fields !== self::ORDER_FIELDS) {
            throw new \InvalidArgumentException('unexpected order fields'); // the message names no field on purpose
        }
        if ($order['notice_accepted'] !== self::NOTICE_VERSION) {
            throw new \InvalidArgumentException('the current notice has to be accepted');
        }
        $agreement = is_string($order['provider']) ? $this->agreement($order['provider'], $now) : null;
        if ($agreement === null) {
            throw new \InvalidArgumentException('no valid agreement with this payee');
        }
        unset($order['notice_accepted']);
        $view = $this->payments->open($order + ['description' => self::DESCRIPTION], $now);
        // If the process stops before this line, repeating open() completes the record.
        $this->db->prepare('INSERT OR IGNORE INTO consultations VALUES (?,?,NULL)')->execute([$view['checkout_id'], $agreement['operator']]);
        return $this->view($view, $now);
    }

    /** @return array<string, mixed> */
    public function observe(string $checkoutId, int $now): array
    {
        $this->record($checkoutId);
        return $this->view($this->payments->observe($checkoutId, $now), $now);
    }

    /** @return array<string, mixed> */
    public function callback(string $raw, string $timestamp, string $signature, callable $readback, int $now): array
    {
        if (!hash_equals(BookingCheckout::sign($timestamp, $raw, $this->callbackSecret), $signature)) {
            throw new \InvalidArgumentException('invalid callback signature');
        }
        $body = json_decode($raw, true, 4);
        $checkoutId = is_array($body) ? ($body['checkout_id'] ?? null) : null;
        $this->record(is_string($checkoutId) ? $checkoutId : ''); // a payment of another kind must stay untouched
        return $this->view($this->payments->callback($raw, $timestamp, $signature, $this->checked($readback), $now), $now);
    }

    /** @return array<string, mixed> */
    public function reconcile(string $checkoutId, callable $readback, int $now): array
    {
        $this->record($checkoutId);
        return $this->view($this->payments->reconcile($checkoutId, $this->checked($readback), $now), $now);
    }

    /**
     * @return array<string, mixed>
     */
    public function requestRefund(string $checkoutId, string $reason, string $approvedBy, int $now): array
    {
        $this->record($checkoutId);
        if (!in_array($reason, self::REFUND_REASONS, true)) {
            throw new \InvalidArgumentException('unknown refund reason');
        }
        $late = $this->payments->observe($checkoutId, $now)['state'] === 'REFUND_DUE';
        if ($reason === 'LATE_PAYMENT' && !$late && $this->record($checkoutId)['refund_reason'] !== $reason) {
            throw new \InvalidArgumentException('the payment was not late');
        }
        $request = $this->payments->requestRefund($checkoutId, $approvedBy, $now);
        $this->db->prepare('UPDATE consultations SET refund_reason = COALESCE(refund_reason, ?) WHERE checkout_id = ?')
            ->execute([$reason, $checkoutId]);
        return $request + ['reason' => $this->record($checkoutId)['refund_reason']];
    }

    /** Evidence about money only. @return array<string, mixed>|null */
    public function evidence(string $checkoutId): ?array
    {
        $this->record($checkoutId);
        return $this->payments->evidence($checkoutId);
    }

    private static function isDemo(mixed $value): bool
    {
        return is_string($value) && preg_match('/^DEMO-[A-Za-z0-9_-]{1,48}$/D', $value) === 1;
    }

    /** @return array{operator: string, valid_until: int, revoked: bool}|null */
    private function agreement(string $provider, int $now): ?array
    {
        $agreement = $this->agreements[$provider] ?? null;
        return $agreement !== null && !$agreement['revoked'] && $now < $agreement['valid_until'] ? $agreement : null;
    }

    /** @return array{checkout_id: string, operator: string, refund_reason: ?string} */
    private function record(string $checkoutId): array
    {
        $find = $this->db->prepare('SELECT * FROM consultations WHERE checkout_id = ?');
        $find->execute([$checkoutId]);
        $row = $find->fetch();
        $find->closeCursor();
        if ($row === false) {
            throw new \InvalidArgumentException('unknown consultation payment');
        }
        return $row;
    }

    /** An answer from another operator than the agreed one becomes a mismatch, never a payment. */
    private function checked(callable $readback): callable
    {
        return function (string $checkoutId) use ($readback): ?array {
            $payment = $readback($checkoutId);
            if (is_array($payment) && ($payment['operator'] ?? null) !== $this->record($checkoutId)['operator']) {
                $payment['payee'] = null;
            }
            return $payment;
        };
    }

    /** @param array<string, mixed> $view @return array<string, mixed> */
    private function view(array $view, int $now): array
    {
        $agreement = $this->agreement($view['payee'], $now);
        $operator = $this->record($view['checkout_id'])['operator'];
        return array_replace($view, [
            'operator' => $operator,
            'can_pay' => $view['can_pay'] && $agreement !== null && $agreement['operator'] === $operator,
            'medical_decision_authority' => false,
            'prescription_issue_authority' => false,
        ]);
    }
}
