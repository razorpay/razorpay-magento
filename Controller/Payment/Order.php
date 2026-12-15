<?php

namespace Razorpay\Magento\Controller\Payment;

use Razorpay\Api\Api;
use Razorpay\Magento\Model\PaymentMethod;
use Magento\Framework\Controller\ResultFactory;
use Razorpay\Magento\Model\TrackPluginInstrumentation;
use Magento\Bundle\Model\Product\Type as BundleType;

class Order extends \Razorpay\Magento\Controller\BaseController
{
    protected $quote;

    protected $checkoutSession;

    protected $_currency = PaymentMethod::CURRENCY;

    protected $logger;

    /**
     * @var \Magento\Razorpay\Model\CheckoutFactory
     */
    protected $checkoutFactory;

    /**
     * @var \Magento\Catalog\Model\Session
     */
    protected $catalogSession;

    /**
     * @var \Razorpay\Magento\Model\Config
     */
    protected $config;

    protected $webhookId;

    protected $active_events;

    /**
     * @var \Magento\Store\Model\StoreManagerInterface
     */
    protected $_storeManager;

    protected $webhookUrl;

    protected $webhooks;

    protected const THREE_DECIMAL_CURRENCIES = ["KWD", "OMR", "BHD"];

    /**
     * Bundle product types that are always treated as bundles.
     *
     * Magento's native bundle type only. Product type codes added by
     * third-party bundle extensions are not known ahead of time, so the
     * merchant supplies them through the "Custom Bundle Product Types"
     * admin config field.
     */
    private const BASE_BUNDLE_PRODUCT_TYPES = [
        BundleType::TYPE_CODE, // 'bundle'
    ];

    private const MAX_DEVICE_ID_LENGTH       = 255;
    private const MAX_USER_AGENT_LENGTH      = 512;
    private const MAX_LINE_ITEM_NAME_LENGTH  = 125;
    private const MAX_LINE_ITEM_SKU_LENGTH   = 128;

    protected $trackPluginInstrumentation;

    /**
     * @var \Razorpay\Magento\Model\Util\OrderAccessGuard
     */
    protected $orderAccessGuard;

    /**
     * @var \Magento\Directory\Model\CountryFactory
     */
    private $countryFactory;

    private $iso3Cache = [];

    /**
     * @var \Magento\Framework\App\Config\ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @param \Magento\Framework\App\Action\Context $context
     * @param \Magento\Customer\Model\Session $customerSession
     * @param \Magento\Checkout\Model\Session $checkoutSession
     * @param \Magento\Razorpay\Model\CheckoutFactory $checkoutFactory
     * @param \Magento\Razorpay\Model\Config\Payment $razorpayConfig
     * @param \Psr\Log\LoggerInterface $logger
     */
    public function __construct(
        \Magento\Framework\App\Action\Context $context,
        \Magento\Customer\Model\Session $customerSession,
        \Magento\Checkout\Model\Session $checkoutSession,
        \Razorpay\Magento\Model\CheckoutFactory $checkoutFactory,
        \Razorpay\Magento\Model\Config $config,
        \Magento\Catalog\Model\Session $catalogSession,
        \Magento\Store\Model\StoreManagerInterface $storeManager,
        \Psr\Log\LoggerInterface $logger,
        TrackPluginInstrumentation $trackPluginInstrumentation,
        \Magento\Directory\Model\CountryFactory $countryFactory,
        \Razorpay\Magento\Model\Util\OrderAccessGuard $orderAccessGuard,
        \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig
    )
    {
        parent::__construct(
            $context,
            $customerSession,
            $checkoutSession,
            $config
        );

        $this->checkoutFactory = $checkoutFactory;
        $this->catalogSession  = $catalogSession;
        $this->config          = $config;
        $this->logger          = $logger;
        $this->webhookId       = null;
        $this->active_events   = [];
        $this->_storeManager   = $storeManager;
        $this->scopeConfig     = $scopeConfig;
        
        $configuredBaseUrl     = $this->getConfiguredBaseUrl($storeManager);

        $this->webhookUrl      = ($configuredBaseUrl === null)
                                    ? ''
                                    : $configuredBaseUrl . 'razorpay/payment/webhook';

        $this->webhooks = (object)[];

        $this->webhooks->entity = 'collection';
        $this->webhooks->items  = [];
        $this->trackPluginInstrumentation = $trackPluginInstrumentation;
        $this->orderAccessGuard           = $orderAccessGuard;
        $this->countryFactory             = $countryFactory;
    }

    /**
     * The store's base URL as configured in web/(un)secure/base_url, without
     * resolving the {{base_url}} placeholder from the request Host header.
     *
     * Returns null when the configured value still contains the placeholder, so
     * the caller can skip webhook registration rather than trust a
     * request-derived URL. A null result is safe: the admin config-save observer
     * (AfterConfigSaveObserver) remains the authoritative registration path.
     *
     * @param \Magento\Store\Model\StoreManagerInterface $storeManager
     * @return string|null
     */
    private function getConfiguredBaseUrl(\Magento\Store\Model\StoreManagerInterface $storeManager)
    {
        try
        {
            $store = $storeManager->getStore();

            $configuredBaseUrl = (string) $this->scopeConfig->getValue(
                \Magento\Store\Model\Store::XML_PATH_SECURE_BASE_URL,
                \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
                $store->getId()
            );

            if ($configuredBaseUrl === '')
            {
                $configuredBaseUrl = (string) $this->scopeConfig->getValue(
                    \Magento\Store\Model\Store::XML_PATH_UNSECURE_BASE_URL,
                    \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
                    $store->getId()
                );
            }
        }
        catch(\Exception $e)
        {
            return null;
        }

        if ($configuredBaseUrl === ''
            || strpos($configuredBaseUrl, \Magento\Store\Model\Store::BASE_URL_PLACEHOLDER) !== false)
        {
            return null;
        }

        return rtrim($configuredBaseUrl, '/') . '/';
    }

    public function execute()
    {
        // Self-heal the webhook registration, but only when the target URL is
        // pinned in configuration. When it is not ({{base_url}} placeholder), skip
        // it here — a request-derived URL must never reach the Razorpay webhook API
        // from this unauthenticated controller.
        if(empty($this->webhookUrl) === false
            && empty($this->config->getConfigData('webhook_triggered_at')) === false)
        {
            $webhookTriggeredAt = (int) $this->config->getConfigData('webhook_triggered_at');

            $domain    = parse_url($this->webhookUrl, PHP_URL_HOST);
            $domain_ip = gethostbyname($domain);

            if (!filter_var($domain_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))
            {
                // @codeCoverageIgnoreStart
                $this->logger->info("Can't enable/disable webhook on $domain or private ip($domain_ip).");

                $properties = [
                    'error_message' => "Can't enable/disable webhook on $domain or private ip($domain_ip).",
                    'file_path' => 'controller/Payment/Order.php',
                    'exception_type' => null,
                    'notes' => 'Webhook creation failed'
                ];

                $this->trackPluginInstrumentation->rzpTrackDataLake('razorpay.std.create.webhook.failed', $properties);
                // @codeCoverageIgnoreEnd
            }
            else if(($webhookTriggeredAt + (24*60*60)) < time())
            {
                try
                {
                    $webhookPresent = $this->getExistingWebhook();

                    $razorpayParams['enable_webhook']                    = $this->config->getConfigData('enable_webhook');
                    $razorpayParams['webhook_events']['value']           = explode (",", $this->config->getConfigData('webhook_events'));
                    $razorpayParams['supported_webhook_events']['value'] = explode (",", $this->config->getConfigData('supported_webhook_events'));

                    if(empty($this->config->getConfigData('webhook_secret')) === false)
                    {
                        $razorpayParams['webhook_secret']['value'] = $this->config->getConfigData('webhook_secret');

                        // @codeCoverageIgnoreStart
                        $this->logger->info("Razorpay Webhook with existing secret.");
                        // @codeCoverageIgnoreEnd
                    }
                    else
                    {
                        $secret = $this->generatePassword();

                        $this->config->setConfigData('webhook_secret',$secret);

                        $razorpayParams['webhook_secret']['value'] = $secret;

                        // @codeCoverageIgnoreStart
                        $this->logger->info("Razorpay Webhook created new secret.");
                        // @codeCoverageIgnoreEnd
                    }

                    $events = [];

                    foreach($razorpayParams['webhook_events']['value'] as $event)
                    {
                        $events[$event] = true;
                    }

                    foreach($this->active_events as $event)
                    {
                        if(in_array($event, $razorpayParams['supported_webhook_events']['value']))
                        {
                            $events[$event] = true;
                        }
                    }

                    if(empty($this->webhookId) === false)
                    {
                        $webhook = $this->rzp->webhook->edit([
                            "url" => $this->webhookUrl,
                            "events" => $events,
                            "secret" => $razorpayParams['webhook_secret']['value'],
                            "active" => true,
                        ], $this->webhookId);

                        $this->config->setConfigData('webhook_triggered_at', time());

                        // @codeCoverageIgnoreStart
                        $this->logger->info("Razorpay Webhook Updated by Admin.");
                        // @codeCoverageIgnoreEnd
                    }
                    else
                    {
                        $webhook = $this->rzp->webhook->create([
                            "url" => $this->webhookUrl,
                            "events" => $events,
                            "secret" => $razorpayParams['webhook_secret']['value'],
                            "active" => true,
                        ]);

                        $this->config->setConfigData('webhook_triggered_at', time());
                        
                        // @codeCoverageIgnoreStart
                        $this->logger->info("Razorpay Webhook Created by Admin");
                        // @codeCoverageIgnoreEnd
                    }
                }
                catch(\Razorpay\Api\Errors\Error $e)
                {
                    // @codeCoverageIgnoreStart
                    $this->logger->info($e->getMessage());
                    // @codeCoverageIgnoreEnd

                    $properties = [
                        'error_message' => $e->getMessage(),
                        'file_path' => 'controller/Payment/Order.php',
                        'exception_type' => get_class($e),
                        'notes' => 'Webhook creation failed',
                    ];
                    $this->trackPluginInstrumentation->rzpTrackDataLake('razorpay.std.create.webhook.failed', $properties);
                }
                catch(\Exception $e)
                {
                    // @codeCoverageIgnoreStart
                    $this->logger->info($e->getMessage());
                    // @codeCoverageIgnoreEnd

                    $properties = [
                        'error_message' => $e->getMessage(),
                        'file_path' => 'controller/Payment/Order.php',
                        'exception_type' => get_class($e),
                        'notes' => 'Webhook creation failed',
                    ];
                    $this->trackPluginInstrumentation->rzpTrackDataLake('razorpay.std.create.webhook.failed', $properties);
                }
            }
        }

        $mazeOrder = $this->checkoutSession->getLastRealOrder();

        $amount = (int) (number_format($mazeOrder->getGrandTotal() * 100, 0, ".", ""));

        $receipt_id = $mazeOrder->getIncrementId();

        $requestBody = json_decode($this->getRequest()->getContent(), true);
        $rawDeviceId = isset($requestBody['device_id']) ? (string)$requestBody['device_id'] : '';
        // Format: {version}.{hex-hash}.{timestamp}.{random} — max 255 chars, safe chars only
        $deviceId = (strlen($rawDeviceId) <= self::MAX_DEVICE_ID_LENGTH && preg_match('/^[a-zA-Z0-9._-]+$/', $rawDeviceId))
            ? $rawDeviceId
            : '';
        $userAgent = substr((string) $this->getRequest()->getServer('HTTP_USER_AGENT', ''), 0, self::MAX_USER_AGENT_LENGTH);

        $clientIp = $this->getClientIp();

        $payment_action = $this->config->getPaymentAction();

        $maze_version = $this->_objectManager->get('Magento\Framework\App\ProductMetadataInterface')->getVersion();
        $module_version =  $this->_objectManager->get('Magento\Framework\Module\ModuleList')->getOne('Razorpay_Magento')['setup_version'];


        //if already order from same session , let make it's to pending state
        $new_order_status = $this->config->getNewOrderStatus();

        $orderModel = $this->_objectManager->get('Magento\Sales\Model\Order')->load($mazeOrder->getEntityId());
        
        if($orderModel->getState() !== 'new')
        {
            $responseContent = [
                'message'   => 'Payment already made for order :' . $receipt_id,
                'parameters' => [],
            ];

            $response = $this->resultFactory->create(ResultFactory::TYPE_JSON);
            $response->setData($responseContent);
            $response->setHttpResponseCode(400);

            $this->logger->critical("Razorpay Order: Payment already made for order :" . $receipt_id,);

            $properties = [
                'error_message' => 'Payment already made for order :' . $receipt_id ?? 'No receipt id found',
                'file_path' => 'controller/Payment/Order.php',
                'exception_type' => null,
                'notes' => 'Mage Order: ' . $receipt_id . ' order creation failed'
            ];
            $this->trackPluginInstrumentation->rzpTrackDataLake('razorpay.std.create.order.failed', $properties);

            return $response;
        }

        $orderModel->setState('new')
                   ->setStatus($new_order_status)
                   ->save();

        if ($payment_action === 'authorize') 
        {
                $payment_capture = 0;
        }
        else
        {
                $payment_capture = 1;
        }

        $code = 400;
        
        $rzpOrderId = null;

        $orderLink = $this->_objectManager->get('Razorpay\Magento\Model\OrderLink')
                        ->getCollection()
                        ->addFilter('order_id', $mazeOrder->getEntityId())
                        ->getFirstItem();

        $rzpOrderId = $orderLink->getRzpOrderId();

        try
        {
            // @codeCoverageIgnoreStart
            $this->logger->info("Razorpay Order: create order started with Magento OrderId:" . $receipt_id
                                    . " and amount:" . $amount);
            // @codeCoverageIgnoreEnd

            if (in_array($mazeOrder->getOrderCurrencyCode(), static::THREE_DECIMAL_CURRENCIES) === true)
            {
                $this->logger->info($mazeOrder->getOrderCurrencyCode() . " currency is not supported at the moment.");
                
                $responseContent = [
                    'message'   => 'Unable to create your order. Please contact support.',
                    'parameters' => []
                ];

                $code = 400;

                $response = $this->resultFactory->create(ResultFactory::TYPE_JSON);
                $response->setData($responseContent);
                $response->setHttpResponseCode($code);

                $properties = [
                    'error_message' => 'currency is not supported at the moment.',
                    'file_path' => 'controller/Payment/Order.php',
                    'exception_type' => null,
                    'notes' => 'Mage Order: order creation failed',
                ];

                $this->trackPluginInstrumentation->rzpTrackDataLake('razorpay.std.create.order.failed', $properties);

                return $response;
            }
            
            if ((isset($rzpOrderId) === false) and
                (empty($rzpOrderId) === true))
            {
                $orderPayload = [
                    'amount'            => $amount,
                    'receipt'           => $receipt_id,
                    'currency'          => $mazeOrder->getOrderCurrencyCode(),
                    'payment_capture'   => $payment_capture,
                    'line_items_total'  => $this->toPaise($mazeOrder->getSubtotal() + $mazeOrder->getDiscountAmount()),
                    'line_items'        => $this->buildLineItems($mazeOrder),
                    'shipping_fee'      => $this->toPaise($mazeOrder->getShippingInclTax()),
                    'customer_details'  => $this->buildCustomerDetails($mazeOrder),
                    'notes' => [
                        'referrer'          => (isset($_SERVER['HTTP_REFERER']) === true) ? $_SERVER['HTTP_REFERER'] : null,
                        'shield_device_id'  => $deviceId,
                        'shield_user_agent' => $userAgent,
                        'shield_client_ip'  => $clientIp,
                    ]
                ];
                
                $order = $this->rzp->order->create($orderPayload);

                if (null !== $order && !empty($order->id))
                {
                    $rzpOrderId = $order->id;

                    // @codeCoverageIgnoreStart
                    $this->logger->info("New Razorpay Order ($rzpOrderId) created for Magento OrderId:" . $receipt_id);
                    // @codeCoverageIgnoreEnd
                }
            }


            $responseContent = [
                'message'   => 'Unable to create your order. Please contact support.',
                'parameters' => []
            ];

            if ((isset($rzpOrderId) === true) and
                (empty($rzpOrderId) === false))
            {
                $is_hosted = false;
                $merchantPreferences    = $this->getMerchantPreferences();

                $responseContent = [
                    'success'           => true,
                    'rzp_order'         => $rzpOrderId,
                    'order_id'          => $receipt_id,
                    'amount'            => $amount,
                    'quote_currency'    => $mazeOrder->getOrderCurrencyCode(),
                    'quote_amount'      => number_format($mazeOrder->getGrandTotal(), 2, ".", ""),
                    'maze_version'      => $maze_version,
                    'module_version'    => $module_version,
                    'is_hosted'         => $merchantPreferences['is_hosted'],
                    'image'             => $merchantPreferences['image'],
                    'embedded_url'      => $merchantPreferences['embedded_url'],
                    'callback_token'    => $this->orderAccessGuard->issueCallbackToken($mazeOrder, $rzpOrderId),
                ];

                $code = 200;

                $this->catalogSession->setRazorpayOrderID($rzpOrderId);

                $quoteId = $mazeOrder->getQuoteId();
                $quote = $this->_objectManager->get('Magento\Quote\Model\Quote')->load($quoteId);

                $quote->setIsActive(false)->save();
            }
        }
        catch(\Razorpay\Api\Errors\Error $e)
        {
            $responseContent = [
                'message'   => $e->getMessage(),
                'parameters' => []
            ];

            $properties = [
                'error_message' => $e->getMessage(),
                'file_path' => 'controller/Payment/Order.php',
                'exception_type' => get_class($e),
                'notes' => 'Mage Order: order creation failed'
            ];

            $return_data = $this->trackPluginInstrumentation->rzpTrackDataLake('razorpay.std.create.order.failed', $properties);

            // @codeCoverageIgnoreStart
            $this->logger->critical("Razorpay Order: Mage Order($receipt_id), Error message from api:" . $e->getMessage());
            // @codeCoverageIgnoreEnd
        }
        catch(\Exception $e)
        {
            $responseContent = [
                'message'   => $e->getMessage(),
                'parameters' => []
            ];

            $properties = [
                'error_message' => $e->getMessage(),
                'file_path' => 'controller/Payment/Order.php',
                'exception_type' => get_class($e),
                'notes' => 'Mage Order: order creation failed'
            ];

            $this->trackPluginInstrumentation->rzpTrackDataLake('razorpay.std.create.order.failed', $properties);

            // @codeCoverageIgnoreStart
            $this->logger->critical("Razorpay Order: Mage Order($receipt_id), Error message:" . $e->getMessage());
            // @codeCoverageIgnoreEnd
        }

        $orderLink->setRzpOrderId($rzpOrderId)
                    ->setOrderId($mazeOrder->getEntityId())
                    ->save();

        $this->logger->info("Data saved in razorpay_sales_order for Mage Order($receipt_id)");

        $response = $this->resultFactory->create(ResultFactory::TYPE_JSON);
        $response->setData($responseContent);
        $response->setHttpResponseCode($code);

        return $response;
    }
    // @codeCoverageIgnoreStart
    public function getOrderID()
    {
        return $this->catalogSession->getRazorpayOrderID();
    }
    // @codeCoverageIgnoreEnd
    /**
     * getExistingWebhook.
     *
     * @return array
     */
    private function getExistingWebhook()
    {
        try
        {
            //fetch all the webhooks
            $webhooks = $this->getWebhooks();

            if(($webhooks->count) > 0 and (empty($this->webhookUrl) === false))
            {
                foreach ($webhooks->items as $key => $webhook)
                {
                    if($webhook->url === $this->webhookUrl)
                    {
                        $this->webhookId = $webhook->id;

                        foreach($webhook->events as $eventKey => $eventActive)
                        {
                            if($eventActive)
                            {
                                $this->active_events[] = $eventKey;
                            }
                        }
                        return ['id' => $webhook->id, 'active_events'=>$this->active_events];
                    }
                }
            }
        }
        catch(\Razorpay\Api\Errors\Error $e)
        {
            // @codeCoverageIgnoreStart
            $this->logger->info($e->getMessage());
            // @codeCoverageIgnoreEnd

            $properties = [
                'error_message' => $e->getMessage(),
                'file_path' => 'controller/Payment/Order.php',
                'exception_type' => get_class($e),
                'notes' => 'Webhook fetch failed'
            ];

            $this->trackPluginInstrumentation->rzpTrackDataLake('razorpay.std.get.webhook.failed', $properties);
        }
        catch(\Exception $e)
        {
            // @codeCoverageIgnoreStart
            $this->logger->info($e->getMessage());
            // @codeCoverageIgnoreEnd

            $properties = [
                'error_message' => $e->getMessage(),
                'file_path' => 'controller/Payment/Order.php',
                'exception_type' => get_class($e),
                'notes' => 'Webhook fetch failed'
            ];

            $this->trackPluginInstrumentation->rzpTrackDataLake('razorpay.std.get.webhook.failed', $properties);
        }

        return ['id' => null,'active_events'=>null];
    }

    function getWebhooks($count=10, $skip=0)
    {
        $webhooks = $this->rzp->webhook->all(['count' => $count, 'skip' => $skip]);

        if ($webhooks['count'] > 0)
        {
            $this->webhooks->items = array_merge($this->webhooks->items, $webhooks['items']);
            $this->webhooks->count = count($this->webhooks->items);

            $this->getWebhooks($count, $this->webhooks->count);
        }

        return $this->webhooks;
    }

    private function generatePassword()
    {
        $digits    = array_flip(range('0', '9'));
        $lowercase = array_flip(range('a', 'z'));
        $uppercase = array_flip(range('A', 'Z'));
        $special   = array_flip(str_split('!@#$%^&*()_+=-}{[}]\|;:<>?/'));
        $combined  = array_merge($digits, $lowercase, $uppercase, $special);

        return str_shuffle( array_rand($digits) .
                            array_rand($lowercase) .
                            array_rand($uppercase) .
                            array_rand($special) .
                            implode(
                                array_rand($combined, rand(8, 12))
                            )
                        );
    }

    protected function getMerchantPreferences()
    {
        $preferences = [];

        $preferences['embedded_url'] = Api::getFullUrl("checkout/embedded");
        $preferences['is_hosted'] = false;
        $preferences['image'] = '';
        
        try
        {
            $api = $this->getPublicRazorpayApiInstance();
            $response = $api->request->request("GET", "preferences");
            
            $preferences['image'] = $response['options']['image'];

            if(isset($response['options']['redirect']) and 
                $response['options']['redirect'] === true)
            {
                $preferences['is_hosted'] = true;
            }
        }
        catch (\Razorpay\Api\Errors\Error $e)
        {
            // @codeCoverageIgnoreStart
            $this->logger->critical('Razorpay Order: Magento Error : ' . $e->getMessage());
            // @codeCoverageIgnoreEnd

            $properties = [
                'error_message' => $e->getMessage(),
                'file_path' => 'controller/Payment/Order.php',
                'exception_type' => get_class($e),
                'notes' => 'Merchant preferences fetch failed'
            ];

            $this->trackPluginInstrumentation->rzpTrackDataLake('razorpay.std.get.preferences.failed', $properties);
        }

        return $preferences;
    }
    // @codeCoverageIgnoreStart
    function getPublicRazorpayApiInstance()
    {
       return new Api($this->config->getKeyId(), "");
    }
    // @codeCoverageIgnoreEnd

    private function toPaise($amount)
    {
        return (int) round((float) ($amount ?? 0) * 100);
    }

    /**
     * Bundle product type codes eligible for child line item handling.
     *
     * The native Magento bundle type is always included. Merchants running a
     * third-party bundle extension get their product type codes added only
     * when "Using Custom Bundle Extension" is enabled in the admin config;
     * those codes are not known ahead of time, so they are merchant-supplied
     * rather than hardcoded.
     *
     * Codes are trimmed, lowercased and de-duplicated because a product type
     * code is matched case-insensitively against the order item's product type.
     *
     * @return string[]
     */
    private function getBundleProductTypes()
    {
        $bundleProductTypes = self::BASE_BUNDLE_PRODUCT_TYPES;

        if ($this->config->isCustomBundleEnabled() === false)
        {
            return $bundleProductTypes;
        }

        $configured = (string) $this->config->getCustomBundleProductTypes();

        foreach (explode(',', $configured) as $productType)
        {
            $productType = strtolower(trim($productType));

            if ($productType !== '' && in_array($productType, $bundleProductTypes, true) === false)
            {
                $bundleProductTypes[] = $productType;
            }
        }

        return $bundleProductTypes;
    }

    private function buildLineItems($order)
    {
        $lineItems = [];

        $mediaUrl = $this->_storeManager->getStore()
                        ->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_MEDIA);
        $bundleChildLineItemsEnabled = $this->config->isBundleChildLineItemsEnabled();
        $visibleItems = $order->getAllVisibleItems();
        foreach ($visibleItems as $item)
            {
                // The bundle check is only meaningful when the feature is enabled,
                // so the product type lookup is skipped entirely otherwise.
                if ($bundleChildLineItemsEnabled === true)
                {
                    $bundleProductTypes = $this->getBundleProductTypes();
                    
                    if (in_array(strtolower((string) $item->getProductType()), $bundleProductTypes, true) === true)
                    {
                        $children = $item->getChildrenItems();
        
                        // Children can be empty when the item was loaded without the
                        // sales order item collection, or the children were not
                        // persisted. In that case the bundle falls back to its own
                        // line item below.
                        if (empty($children) === false)
                        {
                            foreach ($this->buildBundleChildLineItems($item, $children, $mediaUrl) as $childLineItem)
                            {
                                $lineItems[] = $childLineItem;
                            }
        
                            continue;
                        }
                    }
                }
            $lineItems[] = $this->buildLineItem($item, $mediaUrl);
        }

        if ($bundleChildLineItemsEnabled)
        {
            $lineItems = $this->mergeLineItemsBySku($lineItems);
        }

        return $lineItems;
    }

    /**
     * Merge line items that share the same SKU into a single entry.
     *
     * When bundle children are exploded, the same catalog SKU can appear both
     * as a bundle child and as a standalone simple product. This consolidates
     * them so the offer engine sees the total quantity per SKU.
     *
     * Per-unit prices are recalculated as weighted averages based on quantity.
     *
     * @param array $lineItems
     * @return array
     */
    private function mergeLineItemsBySku(array $lineItems)
    {
        $grouped = [];

        foreach ($lineItems as $item)
        {
            $sku = $item['sku'];

            if (isset($grouped[$sku]) === false)
            {
                $grouped[$sku] = $item;
                continue;
            }

            $existing = $grouped[$sku];
            $existingQty = $existing['quantity'];
            $incomingQty = $item['quantity'];
            $totalQty = $existingQty + $incomingQty;

            // weighted average per-unit amounts
            $grouped[$sku]['price'] = intdiv(
                $existing['price'] * $existingQty + $item['price'] * $incomingQty,
                $totalQty
            );
            $grouped[$sku]['offer_price'] = intdiv(
                $existing['offer_price'] * $existingQty + $item['offer_price'] * $incomingQty,
                $totalQty
            );
            $grouped[$sku]['tax_amount'] = intdiv(
                $existing['tax_amount'] * $existingQty + $item['tax_amount'] * $incomingQty,
                $totalQty
            );
            $grouped[$sku]['quantity'] = $totalQty;
        }

        return array_values($grouped);
    }

    private function buildBundleChildLineItems($parentItem, array $children, $mediaUrl)
    {
        $parentQty = max(1, (int)($parentItem->getQtyOrdered() ?? 0));
        $priceTotal = $this->toPaise($parentItem->getPrice()) * $parentQty;
        $offerTotal = max(0, $priceTotal - $this->toPaise((float)$parentItem->getDiscountAmount()));
        $taxTotal = $this->toPaise((float)$parentItem->getTaxAmount());
        $weights = [];
        $childQties = [];
        $childProducts = [];

        foreach ($children as $index => $childItem)
        {
            $childQty = max(1, (int)($childItem->getQtyOrdered() ?? 0));
            $childQties[$index] = $childQty;
            $originalPrice = (float)($childItem->getOriginalPrice() ?? 0);

            if ($originalPrice <= 0)
            {
                $originalPrice = (float)($childItem->getPrice() ?? 0);
            }

            $product = $childItem->getProduct();
            $childProducts[$index] = $product;

            if ($originalPrice <= 0 && $product)
            {
                $originalPrice = (float)($product->getPrice() ?? 0);
            }

            $weights[] = $this->toPaise($originalPrice) * $childQty;
        }

        if (array_sum($weights) === 0)
        {
            $weights = array_fill(0, count($children), 1);
        }

        $allAllocations = $this->allocateAmounts(
            ['price' => $priceTotal, 'offer_price' => $offerTotal, 'tax_amount' => $taxTotal],
            $weights
        );
        $lineItems = [];

        foreach ($children as $index => $childItem)
        {
            $childQty = $childQties[$index];
            $amounts = [
                'price'       => intdiv($allAllocations['price'][$index], $childQty),
                'offer_price' => intdiv($allAllocations['offer_price'][$index], $childQty),
                'tax_amount'  => intdiv($allAllocations['tax_amount'][$index], $childQty),
            ];

            $lineItems[] = $this->buildLineItem($childItem, $mediaUrl, $amounts, true, $childProducts[$index]);
        }

        return $lineItems;
    }

    /**
     * Allocate multiple totals across children by weight in a single pass.
     *
     * @param array $totals  associative array of key => total amount
     * @param array $weights numeric weights for distribution
     * @return array         associative array of key => allocations array
     */
    private function allocateAmounts(array $totals, array $weights)
    {
        $count = count($weights);
        $weightTotal = array_sum($weights);
        $result = [];

        foreach ($totals as $key => $total)
        {
            if ($total <= 0)
            {
                $result[$key] = array_fill(0, $count, 0);
                continue;
            }

            $allocations = [];
            $allocated = 0;

            foreach ($weights as $weight)
            {
                $amount = intdiv($total * $weight, $weightTotal);
                $allocations[] = $amount;
                $allocated += $amount;
            }

            $remainder = $total - $allocated;

            if ($remainder > 0)
            {
                $weightedIndexes = array_keys(array_filter($weights));
                $weightedCount = count($weightedIndexes);

                for ($i = 0; $remainder > 0; $remainder--, $i++)
                {
                    $allocations[$weightedIndexes[$i % $weightedCount]]++;
                }
            }

            $result[$key] = $allocations;
        }

        return $result;
    }

    private function buildLineItem($item, $mediaUrl, $amounts = null, $useProductSku = false, $product = null)
    {
        if ($product === null)
        {
            $product = $item->getProduct();
        }
        $imageUrl   = '';
        $productUrl = '';

        if ($product)
        {
            $imageUrl = $product->getImage()
                ? $mediaUrl . 'catalog/product' . $product->getImage()
                : '';
            try
            {
                $productUrl = $product->getProductUrl();
            }
            catch (\Exception $e)
            {
                $productUrl = '';
            }
        }

        $qty = (int)($item->getQtyOrdered() ?? 0);

        if ($amounts !== null)
        {
            $price      = $amounts['price'];
            $offerPrice = $amounts['offer_price'];
            $taxAmount  = $amounts['tax_amount'];
        }
        else
        {
            $price = $this->toPaise($item->getPrice());
            // intdiv intentionally floors per-item discount; remainder (≤ qty-1 paise) is absorbed into line_items_total
            $discount = ($qty > 0 && $item->getDiscountAmount())
                ? intdiv($this->toPaise((float)$item->getDiscountAmount()), $qty)
                : 0;
            $offerPrice = max(0, $price - $discount);
            $taxAmount  = ($qty > 0) ? intdiv($this->toPaise((float)$item->getTaxAmount()), $qty) : 0;
        }

        $name = substr((string)$item->getName(), 0, self::MAX_LINE_ITEM_NAME_LENGTH);
        $rawSku = ($useProductSku && $product && $product->getSku())
            ? $product->getSku()
            : $item->getSku();
        $sku = substr((string)$rawSku, 0, self::MAX_LINE_ITEM_SKU_LENGTH);

        return [
            'type'        => 'e-commerce',
            'sku'         => $sku,
            'variant_id'  => (string)$item->getProductId(),
            'price'       => $price,
            'offer_price' => $offerPrice,
            'tax_amount'  => $taxAmount,
            'quantity'    => $qty,
            'name'        => $name,
            'description' => $name,
            'image_url'   => $imageUrl,
            'product_url' => $productUrl,
        ];
    }

    private function buildCustomerDetails($order)
    {
        $billingAddress = $order->getBillingAddress();

        $name = trim((string)$order->getCustomerFirstname() . ' ' . (string)$order->getCustomerLastname());
        if (empty($name) && $billingAddress)
        {
            $name = trim((string)$billingAddress->getName());
        }
        return [
            'name'             => $name,
            'contact'          => $billingAddress ? (string)$billingAddress->getTelephone() : '',
            'email'            => (string)($order->getCustomerEmail() ?? ''),
            'insights'         => [
                'has_account'  => ($order->getCustomerId() !== null),
            ],
            'billing_address'  => $this->buildAddress($billingAddress),
            'shipping_address' => $this->buildAddress($order->getShippingAddress() ?: $billingAddress),
        ];
    }

    private function buildAddress($address)
    {
        if (empty($address))
        {
            return [];
        }

        $iso2 = (string)($address->getCountryId() ?? '');

        if (!isset($this->iso3Cache[$iso2]))
        {
            $iso3 = $iso2;
            if (!empty($iso2))
            {
                $countryModel = $this->countryFactory->create()->loadByCode($iso2);
                $iso3         = $countryModel->getData('iso3_code') ?: $iso2;
            }
            $this->iso3Cache[$iso2] = $iso3;
        }

        return [
            'line1'     => (string)$address->getStreetLine(1),
            'line2'     => (string)$address->getStreetLine(2),
            'city'      => (string)$address->getCity(),
            'state'     => (string)$address->getRegion(),
            'zipcode'   => (string)$address->getPostcode(),
            'country'   => $this->iso3Cache[$iso2],
            'name'      => (string)($address->getName() ?? ''),
            'contact'   => (string)($address->getTelephone() ?? ''),
            'latitude'  => null,
            'longitude' => null,
        ];
    }

    private function getClientIp()
    {
        $request = $this->getRequest();
        $ip = $request->getClientIp(true);

        // XFF can be "clientIp, proxy1, proxy2" — take only the first
        if (strpos($ip, ',') !== false) {
            $ip = trim(explode(',', $ip)[0]);
        }

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }
}
