<?php

namespace Razorpay\Magento\Model;

use \Magento\Framework\App\Config\ScopeConfigInterface;
use \Magento\Framework\App\Config\Storage\WriterInterface;
use \Magento\Framework\Encryption\EncryptorInterface;
use \Psr\Log\LoggerInterface;

class Config
{
    const KEY_ALLOW_SPECIFIC = 'allowspecific';
    const KEY_SPECIFIC_COUNTRY = 'specificcountry';
    const KEY_ACTIVE = 'active';
    const KEY_PUBLIC_KEY = 'key_id';
    const KEY_PRIVATE_KEY = 'key_secret';
    const KEY_MERCHANT_NAME_OVERRIDE = 'merchant_name_override';
    const KEY_PAYMENT_ACTION = 'rzp_payment_action';
    const KEY_AUTO_INVOICE = 'auto_invoice';
    const KEY_NEW_ORDER_STATUS = 'order_status';
    const ENABLE_WEBHOOK = 'enable_webhook';
    const WEBHOOK_SECRET = 'webhook_secret';
    const ENABLE_PENDING_ORDERS_CRON = 'enable_pending_orders_cron';
    const PENDING_ORDER_TIMEOUT = 'pending_orders_timeout';
    const PENDING_ORDER_AGE = 'pending_orders_age';
    const ENABLE_RESET_CART_CRON = 'enable_reset_cart_cron';
    const RESET_CART_ORDERS_TIMEOUT = 'reset_cart_orders_timeout';
    const DISABLE_UPGRADE_NOTICE = 'disable_upgrade_notice';
    const ENABLE_CUSTOM_PAID_ORDER_STATUS = 'enable_custom_paid_order_status';
    const CUSTOM_PAID_ORDER_STATUS = 'custom_paid_order_status';
    const ENABLE_UPDATE_ORDER_CRON_V1 = 'enable_update_order_cron_v1';
    const ENABLED_DEBUG_MODE = 'enable_debug_mode';
    const ENABLE_BUNDLE_CHILD_LINE_ITEMS = 'enable_bundle_child_line_items';
    /**
     * @var string
     */
    protected $methodCode = 'razorpay';

    /**
     * @var ScopeConfigInterface
     */
    protected $scopeConfig;

    protected $configWriter;

    /**
     * @var EncryptorInterface
     */
    protected $encryptor;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @var int
     */
    protected $storeId = null;

    /**
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        WriterInterface $configWriter,
        EncryptorInterface $encryptor,
        LoggerInterface $logger
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->configWriter = $configWriter;
        $this->encryptor = $encryptor;
        $this->logger = $logger;
    }

    /**
     * @return string
     */
    public function getMerchantNameOverride()
    {
        return $this->getConfigData(self::KEY_MERCHANT_NAME_OVERRIDE);
    }

    public function getKeyId()
    {
        return $this->getConfigData(self::KEY_PUBLIC_KEY);
    }

    public function isWebhookEnabled()
    {
        return (bool) (int) $this->getConfigData(self::ENABLE_WEBHOOK, $this->storeId);
    }

    public function getWebhookSecret()
    {
        return $this->getConfigData(self::WEBHOOK_SECRET);
    }
    
    public function isCancelPendingOrderCronEnabled()
    {
        return (bool) (int) $this->getConfigData(self::ENABLE_PENDING_ORDERS_CRON, $this->storeId);
    }

    public function getPendingOrderTimeout()
    {
        return (int) $this->getConfigData(self::PENDING_ORDER_TIMEOUT);
    }

    public function getPendingOrderAge()
    {
        return (int) $this->getConfigData(self::PENDING_ORDER_AGE);
    }

    public function isCancelResetCartOrderCronEnabled()
    {
        return (bool) (int) $this->getConfigData(self::ENABLE_RESET_CART_CRON, $this->storeId);
    }

    public function getResetCartOrderTimeout()
    {
        return (int) $this->getConfigData(self::RESET_CART_ORDERS_TIMEOUT);
    }

    public function isUpdateOrderCronV1Enabled()
    {
        return (bool) (int) $this->getConfigData(self::ENABLE_UPDATE_ORDER_CRON_V1, $this->storeId);
    }
    
    public function isCustomPaidOrderStatusEnabled()
    {
        return (bool) (int) $this->getConfigData(self::ENABLE_CUSTOM_PAID_ORDER_STATUS, $this->storeId);
    }

    public function getCustomPaidOrderStatus()
    {
        return $this->getConfigData(self::CUSTOM_PAID_ORDER_STATUS);
    }

    public function getPaymentAction()
    {
        return $this->getConfigData(self::KEY_PAYMENT_ACTION);
    }

    public function getNewOrderStatus()
    {
        return $this->getConfigData(self::KEY_NEW_ORDER_STATUS);
    }

    /**
     * @param int $storeId
     * @return $this
     */
    public function setStoreId($storeId)
    {
        $this->storeId = $storeId;
        return $this;
    }

    public function isDebugModeEnabled()
    {
        return (bool) (int) $this->getConfigData(self::ENABLED_DEBUG_MODE, $this->storeId);
    }

    /**
     * Whether bundle child SKUs should be included in order line items.
     *
     * @return bool
     */
    public function isBundleChildLineItemsEnabled()
    {
        return (bool) (int) $this->getConfigData(
            self::ENABLE_BUNDLE_CHILD_LINE_ITEMS,
            $this->storeId
        );
    }

    /**
     * Retrieve information from payment configuration
     *
     * @param string $field
     * @param null|string $storeId
     *
     * @return mixed
     */
    public function getConfigData($field, $storeId = null)
    {
        if ($storeId == null) {
            $storeId = $this->storeId;
        }

        $code = $this->methodCode;

        $path = 'payment/' . $code . '/' . $field;
        $value = $this->scopeConfig->getValue($path, \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId);

        if (in_array($field, [self::KEY_PRIVATE_KEY, self::WEBHOOK_SECRET], true)
            && is_string($value)
            && $value !== ''
            && $this->isEncryptedValue($value)
        ) {
            $decryptionFailed = false;
            try {
                $decryptedValue = (string) $this->encryptor->decrypt($value);
            } catch (\Throwable $e) {
                $decryptedValue = '';
                $decryptionFailed = true;
                $this->logger->warning('Unable to decrypt Razorpay configuration secret.', [
                    'field' => $field,
                    'exception' => get_class($e),
                ]);
            }

            if ($decryptedValue === '') {
                if ($decryptionFailed === false) {
                    $this->logger->warning('Unable to decrypt Razorpay configuration secret.', [
                        'field' => $field,
                    ]);
                }
                return '';
            }

            return $decryptedValue;
        }

        return $value;
    }

    /**
     * Set information from payment configuration
     *
     * @param string $field
     * @param string $value
     * @param null|string $storeId
     *
     * @return mixed
     */
    public function setConfigData($field, $value)
    {
        $code = $this->methodCode;

        $path = 'payment/' . $code . '/' . $field;

        if (in_array($field, [self::KEY_PRIVATE_KEY, self::WEBHOOK_SECRET], true)
            && is_string($value)
            && $value !== ''
            && $this->isEncryptedValue($value) === false)
        {
            $value = $this->encryptor->encrypt($value);
        }

        return $this->configWriter->save($path, $value);
    }

    private function isEncryptedValue(string $value): bool
    {
        return preg_match('/^\\d+:\\d+:[^:]+(?::[^:]+)?$/', $value) === 1;
    }

    /**
     * @return bool
     */
    public function isActive()
    {
        return (bool) (int) $this->getConfigData(self::KEY_ACTIVE, $this->storeId);
    }

    /**
     * @return bool
     */
    public function canAutoGenerateInvoice()
    {
        return (bool) (int) $this->getConfigData(self::KEY_AUTO_INVOICE, $this->storeId);
    }

    /**
     * To check billing country is allowed for the payment method
     *
     * @param string $country
     * @return bool
     */
    public function canUseForCountry($country)
    {
        /*
        for specific country, the flag will set up as 1
        */
        if ($this->getConfigData(self::KEY_ALLOW_SPECIFIC) == 1) {
            $availableCountries = explode(',', $this->getConfigData(self::KEY_SPECIFIC_COUNTRY));
            if (!in_array($country, $availableCountries)) {
                return false;
            }
        }

        return true;
    }
}
