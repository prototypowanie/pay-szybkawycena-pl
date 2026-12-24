<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/PartnerCommission.php';

use Onitok\Channel\PartnerCommission;

function assertPc(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$ledger = [];

// 1. 1 000 PLN goods (excluded) + 100 PLN eligible addon @ 10% = 10 PLN (1000 gr)
$first = PartnerCommission::settleAddon($ledger, 'ord-pay-01', 100000, 10000, 1000);
assertPc($first['status'] === 'settled', 'initial settlement recorded');
assertPc($first['commission_minor'] === 1000, 'commission is exactly 10.00 PLN (1000 gr)');
assertPc($first['goods_excluded_minor'] === 100000, '1000 PLN goods excluded from commission base');
assertPc($first['deployment_profit_share_separate'] === true, 'deployment profit share stays separate');

// 2. Duplicate settlement does not double commission
$dup = PartnerCommission::settleAddon($ledger, 'ord-pay-01', 100000, 10000, 1000);
assertPc($dup['status'] === 'already_settled', 'duplicate settlement blocked');
assertPc($dup['delta_commission_minor'] === 0, 'duplicate delta is 0');
assertPc($dup['commission_minor'] === 1000, 'total commission remains 1000 gr');

// 3. Full refund of the 100 PLN addon resets commission to 0
$refund = PartnerCommission::refundAddon($ledger, 'ord-pay-01', 10000);
assertPc($refund['status'] === 'fully_refunded', 'addon fully refunded');
assertPc($refund['clawback_minor'] === 1000, 'clawback equals original 1000 gr');
assertPc($refund['commission_minor'] === 0, 'net commission after full refund is 0');
assertPc($refund['deployment_profit_share_separate'] === true, 'profit share remains separate on refund');

// 4. Over-refund rejected
$threw = false;
try {
    PartnerCommission::refundAddon($ledger, 'ord-pay-01', 1);
} catch (\InvalidArgumentException $e) {
    $threw = true;
}
assertPc($threw, 'over-refund rejected');

echo "PASS prototypowanie/pay-szybkawycena-pl partner commission parity (PAY-01)\n";
