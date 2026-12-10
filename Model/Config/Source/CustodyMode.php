<?php
/**
 * OxPay Custody Mode Config Source Model.
 *
 * @copyright Copyright (c) 2026 OxWallet / OxLabs (https://oxwallet.app/oxpay)
 * @license   MIT
 */

declare(strict_types=1);

namespace OxLabs\OxPay\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

class CustodyMode implements OptionSourceInterface
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => '', 'label' => __('Use Store Default')],
            ['value' => 'non_custodial', 'label' => __('Non-Custodial (Direct to Merchant Wallet)')],
            ['value' => 'custodial', 'label' => __('Custodial (OxPay Merchant Vault)')],
        ];
    }
}
