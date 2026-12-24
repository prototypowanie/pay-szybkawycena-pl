<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\Channel;

/**
 * Deterministic partner commission and refund calculator separate from
 * deployment profit share (PAY-01).
 *
 * Uses integer minor units (grosze) and basis points (1000 bps = 10%).
 */
final class PartnerCommission
{
    public const DEFAULT_COMMISSION_BPS = 1000;

    /**
     * Calculate commission solely on the eligible add-on (goods excluded).
     *
     * @param array<string, array{commission_minor: int, eligible_addon_minor: int, refunded_addon_minor: int}> $ledger
     * @return array<string, mixed>
     */
    public static function settleAddon(
        array &$ledger,
        string $settlementId,
        int $goodsMinor,
        int $eligibleAddonMinor,
        int $commissionBps = self::DEFAULT_COMMISSION_BPS
    ): array {
        if ($settlementId === '') {
            throw new \InvalidArgumentException('settlementId must be non-empty');
        }
        if ($goodsMinor < 0 || $eligibleAddonMinor < 0) {
            throw new \InvalidArgumentException('amounts must be non-negative');
        }
        if ($commissionBps < 0 || $commissionBps > 10000) {
            throw new \InvalidArgumentException('commissionBps must be within [0, 10000]');
        }

        if (isset($ledger[$settlementId])) {
            return [
                'status' => 'already_settled',
                'settlement_id' => $settlementId,
                'delta_commission_minor' => 0,
                'commission_minor' => $ledger[$settlementId]['commission_minor'],
                'goods_excluded_minor' => $goodsMinor,
                'deployment_profit_share_separate' => true,
            ];
        }

        $commissionMinor = intdiv($eligibleAddonMinor * $commissionBps, 10000);
        $ledger[$settlementId] = [
            'commission_minor' => $commissionMinor,
            'eligible_addon_minor' => $eligibleAddonMinor,
            'refunded_addon_minor' => 0,
            'commission_bps' => $commissionBps,
        ];

        return [
            'status' => 'settled',
            'settlement_id' => $settlementId,
            'delta_commission_minor' => $commissionMinor,
            'commission_minor' => $commissionMinor,
            'goods_excluded_minor' => $goodsMinor,
            'deployment_profit_share_separate' => true,
        ];
    }

    /**
     * Apply an add-on refund; full refund reduces net partner commission to 0.
     *
     * @param array<string, array{commission_minor: int, eligible_addon_minor: int, refunded_addon_minor: int, commission_bps?: int}> $ledger
     * @return array<string, mixed>
     */
    public static function refundAddon(
        array &$ledger,
        string $settlementId,
        int $refundMinor
    ): array {
        if (!isset($ledger[$settlementId])) {
            throw new \InvalidArgumentException("unknown settlementId: {$settlementId}");
        }
        if ($refundMinor < 0) {
            throw new \InvalidArgumentException('refundMinor must be non-negative');
        }

        $entry = $ledger[$settlementId];
        $maxRefundable = $entry['eligible_addon_minor'] - $entry['refunded_addon_minor'];
        if ($refundMinor > $maxRefundable) {
            throw new \InvalidArgumentException('refund exceeds remaining eligible add-on amount');
        }

        $newRefunded = $entry['refunded_addon_minor'] + $refundMinor;
        $remainingAddon = $entry['eligible_addon_minor'] - $newRefunded;
        $bps = $entry['commission_bps'] ?? self::DEFAULT_COMMISSION_BPS;
        $nextCommission = intdiv($remainingAddon * $bps, 10000);
        $clawback = $entry['commission_minor'] - $nextCommission;

        $ledger[$settlementId]['refunded_addon_minor'] = $newRefunded;
        $ledger[$settlementId]['commission_minor'] = $nextCommission;

        return [
            'status' => $remainingAddon === 0 ? 'fully_refunded' : 'partially_refunded',
            'settlement_id' => $settlementId,
            'clawback_minor' => $clawback,
            'commission_minor' => $nextCommission,
            'remaining_addon_minor' => $remainingAddon,
            'deployment_profit_share_separate' => true,
        ];
    }
}
