<?php

declare(strict_types=1);

namespace Razorpay\Magento\Setup\Patch\Data;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

class EncryptSecrets implements DataPatchInterface
{
    private const SECRET_PATHS = [
        'payment/razorpay/key_secret',
        'payment/razorpay/webhook_secret',
    ];

    /**
     * @var ModuleDataSetupInterface
     */
    private $moduleDataSetup;

    /**
     * @var EncryptorInterface
     */
    private $encryptor;

    public function __construct(
        ModuleDataSetupInterface $moduleDataSetup,
        EncryptorInterface $encryptor
    ) {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->encryptor = $encryptor;
    }

    public function apply()
    {
        $this->moduleDataSetup->startSetup();

        $connection = $this->moduleDataSetup->getConnection();
        $configTable = $this->moduleDataSetup->getTable('core_config_data');
        $select = $connection->select()
            ->from($configTable, ['config_id', 'path', 'value'])
            ->where('path IN (?)', self::SECRET_PATHS);

        foreach ($connection->fetchAll($select) as $configuration) {
            $value = (string) $configuration['value'];
            if ($value === '' || $this->isEncrypted($value)) {
                continue;
            }

            $connection->update(
                $configTable,
                ['value' => $this->encryptor->encrypt($value)],
                $connection->quoteInto('config_id = ?', $configuration['config_id'])
            );
        }

        $this->moduleDataSetup->endSetup();

        return $this;
    }

    private function isEncrypted(string $value): bool
    {
        return preg_match('/^\d+:\d+:[^:]+(?::[^:]+)?$/', $value) === 1;
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }
}
