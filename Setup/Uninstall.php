<?php

declare(strict_types=1);

namespace TlyPay\Payment\Setup;

use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\UninstallInterface;

/**
 * Deletes data this module owns when Magento runs `module:uninstall --remove-data`.
 *
 * That covers the connection settings, the Website `client_ref`, the payment method and module
 * config sections in every scope, and the two extension tables. A plain module removal keeps
 * them, so a reinstall keeps the same `client_ref`.
 */
class Uninstall implements UninstallInterface
{
    /** Config path prefixes owned by this module; matched exactly, not with SQL wildcards. */
    private const CONFIG_PREFIXES = [
        'payment/tly_pay/',
        'payment/tly_pay_connection/',
        'payment/tly_pay_installation/',
        'tly_pay/',
    ];

    /** The inbox is dropped before the Payment associations it names. */
    private const TABLES = ['tly_pay_webhook_event', 'tly_pay_payment'];

    public function uninstall(SchemaSetupInterface $setup, ModuleContextInterface $context): void
    {
        $setup->startSetup();
        $db = $setup->getConnection();
        $configTable = $setup->getTable('core_config_data');
        foreach (self::CONFIG_PREFIXES as $prefix) {
            $db->query('DELETE FROM `' . $configTable . '` '
                . 'WHERE SUBSTR(`path`, 1, :length) = :prefix', [
                    'length' => strlen($prefix), 'prefix' => $prefix,
                ]);
        }
        foreach (self::TABLES as $table) {
            $db->dropTable($setup->getTable($table));
        }
        $setup->endSetup();
    }
}
