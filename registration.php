<?php
/**
 * OxPay Crypto Payment Gateway for Magento 2 / Adobe Commerce.
 *
 * @copyright Copyright (c) 2026 OxWallet / OxLabs (https://oxwallet.app/oxpay)
 * @license   MIT
 */

declare(strict_types=1);

use Magento\Framework\Component\ComponentRegistrar;

ComponentRegistrar::register(
    ComponentRegistrar::MODULE,
    'OxLabs_OxPay',
    __DIR__
);
