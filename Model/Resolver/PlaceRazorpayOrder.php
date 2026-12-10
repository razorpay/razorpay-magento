<?php
declare (strict_types = 1);

namespace Razorpay\Magento\Model\Resolver;

use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\QuoteGraphQl\Model\Cart\GetCartForUser;
use Magento\Quote\Api\CartManagementInterface;
use Razorpay\Magento\Model\PaymentMethod;
use Razorpay\Magento\Model\Config;
use Razorpay\Magento\Model\TrackPluginInstrumentation;

class PlaceRazorpayOrder implements ResolverInterface
{
    /**
     * @var \Magento\Framework\App\Config\ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * @var \Magento\Quote\Api\CartManagementInterface
     */
    protected $cartManagement;

    /**
     * @var \Magento\Framework\App\ObjectManager
     */
    protected $_objectManager;

    /**
     * @var \Magento\Sales\Api\Data\OrderInterface
     */
    protected $order;

    /**
     * @var \Psr\Log\LoggerInterface
     */
    protected $logger;

    /**
     * @var \Magento\QuoteGraphQl\Model\Cart\GetCartForUser
     */
    protected $getCartForUser;

    protected $rzp;

    protected const THREE_DECIMAL_CURRENCIES = ["KWD", "OMR", "BHD"];

    /**
     * @var \Razorpay\Magento\Model\Config
     */
    protected $config;

    /**
     * @var \Razorpay\Magento\Model\TrackPluginInstrumentation
     */
    protected $trackPluginInstrumentation;

    /**
     * @var \Razorpay\Magento\Model\Util\OrderAccessGuard
     */
    protected $orderAccessGuard;

    /**
     * @var \Razorpay\Magento\Model\Util\CallerIdentity
     */
    protected $callerIdentity;

    /**
     * @var \Magento\Store\Model\StoreManagerInterface
     */
    protected $storeManager;

    /**
     * @param \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig
     * @param GetCartForUser $getCartForUser
     * @param \Magento\Quote\Api\CartManagementInterface $cartManagement
     * @param PaymentMethod $paymentMethod
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     * @param \Psr\Log\LoggerInterface $logger
     * @param \Razorpay\Magento\Model\Config $config
     */
    public function __construct(
        \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig,
        GetCartForUser $getCartForUser,
        \Magento\Quote\Api\CartManagementInterface $cartManagement,
        PaymentMethod $paymentMethod,
        \Magento\Sales\Api\Data\OrderInterface $order,
        \Psr\Log\LoggerInterface $logger,
        \Razorpay\Magento\Model\Config $config,
        TrackPluginInstrumentation $trackPluginInstrumentation,
        \Razorpay\Magento\Model\Util\OrderAccessGuard $orderAccessGuard,
        \Razorpay\Magento\Model\Util\CallerIdentity $callerIdentity,
        \Magento\Store\Model\StoreManagerInterface $storeManager
    )
    {
        $this->scopeConfig    = $scopeConfig;
        $this->getCartForUser = $getCartForUser;
        $this->cartManagement = $cartManagement;
        $this->rzp            = $paymentMethod->setAndGetRzpApiInstance();
        $this->_objectManager = \Magento\Framework\App\ObjectManager::getInstance();
        $this->order          = $order;
        $this->logger         = $logger;
        $this->config          = $config;
        $this->trackPluginInstrumentation = $trackPluginInstrumentation;
        $this->orderAccessGuard           = $orderAccessGuard;
        $this->callerIdentity             = $callerIdentity;
        $this->storeManager               = $storeManager;
    }

    /**
     * @inheritdoc
     */
    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null)
    {
        $this->logger->info('graphQL: Creating Razorpay Order');

        if (empty($args['order_id']))
        {
            $this->logger->critical('graphQL: Input Exception: Required parameter "order_id" is missing');

            $properties = [
                "error_message" => "Required parameter 'order_id' is missing",
                "file_path" => "model/Resolver/PlaceRazorpayOrder.php",
                "exception_type" => null,
                "notes" => "graphql: validation failed for order_id",
            ];

            $this->trackPluginInstrumentation->rzpTrackDataLake('razorpay.std.graphql.placeorder.validation.failed', $properties);
            
            throw new GraphQlInputException(__('Required parameter "order_id" is missing'));
        }

        if(empty($args['referrer']))
        {
            $this->logger->critical('graphQL: Input Exception: Required parameter "referrer" is missing');

            $properties = [
                "error_message" => "Required parameter 'referrer' is missing",
                "file_path" => "model/Resolver/PlaceRazorpayOrder.php",
                "exception_type" => null,
                "notes" => "graphql: validation failed for referrer",
            ];

            $this->trackPluginInstrumentation->rzpTrackDataLake('razorpay.std.graphql.placeorder.validation.failed', $properties);

            throw new GraphQlInputException(__('Required parameter "referrer" is missing'));
        }

        if (!preg_match("/\b(?:(?:https?|ftp):\/\/|www\.)[-a-z0-9+&@#\/%?=~_|!:,.;]*[-a-z0-9+&@#\/%=~_|]/i", $args['referrer'])) {
            $this->logger->critical('graphQL: Input Exception: "referrer" is invalid');

            $properties = [
                "error_message" => "Parameter 'referrer' is invalid",
                "file_path" => "model/Resolver/PlaceRazorpayOrder.php",
                "exception_type" => null,
                "notes" => "graphql: validation failed for referrer",
            ];

            $this->trackPluginInstrumentation->rzpTrackDataLake('razorpay.std.graphql.placeorder.validation.failed', $properties);

            throw new GraphQlInputException(__('Parameter "referrer" is invalid'));
        }

        try
        {
            $storeScope = \Magento\Store\Model\ScopeInterface::SCOPE_STORE;
            $order_id   = $args['order_id'];
            $referrer   = $args['referrer'];

            $this->logger->info('graphQL: Order ID: ' . $order_id);

            $order = $this->order->load($order_id, $this->order::INCREMENT_ID);

            $orderLink = $this->_objectManager->get('Razorpay\Magento\Model\OrderLink')
                        ->getCollection()
                        ->addFilter('order_id', $order->getEntityId())
                        ->getFirstItem();

            $existingRzpOrderId = (string) $orderLink->getRzpOrderId();

            // The order id comes from the request and is sequential, so the
            // caller must prove ownership before we mint a Razorpay order or
            // overwrite the existing one.
            $this->orderAccessGuard->assertOwnerForGraphQl(
                $order,
                $this->callerIdentity->customerId($context),
                isset($args['masked_cart_id']) === true ? (string) $args['masked_cart_id'] : null,
                isset($args['token']) === true ? (string) $args['token'] : null,
                $existingRzpOrderId
            );
            $this->orderAccessGuard->assertStore($order, (int) $this->storeManager->getStore()->getId());
            $this->orderAccessGuard->assertPayable($order);

            // Reuse the Razorpay order already linked to this Magento order.
            // Minting a second one would break the payment a buyer is making.

            if ($existingRzpOrderId !== '')
            {
                // A linked Razorpay order is only reusable if it can still be
                // paid and covers this cart. Returning it blind handed the
                // storefront an order that could never complete (already paid,
                // or created for a different amount) and no replacement was
                // minted, so the buyer was stuck.
                if ($this->isReusableRazorpayOrder($order, $existingRzpOrderId) === true)
                {
                    return [
                        'success'        => true,
                        'rzp_order_id'   => $existingRzpOrderId,
                        'order_id'       => $order_id,
                        'amount'         => number_format((float) $order->getGrandTotal(), 2, ".", ""),
                        'currency'       => $order->getOrderCurrencyCode(),
                        'callback_token' => $this->orderAccessGuard->issueCallbackToken($order, $existingRzpOrderId),
                        'message'        => 'Razorpay Order already created for this order',
                    ];
                }

                $this->logger->critical(
                    'graphQL: linked Razorpay order ' . $existingRzpOrderId
                    . ' is not reusable for Order ID: ' . $order_id
                    . '; minting a replacement'
                );
            }

            $order_grand_total          = $order->getGrandTotal();
            $order_currency_code        = $order->getOrderCurrencyCode();
            $order_base_discount_amount = $order->getBaseDiscountAmount();

            if (null === $order_grand_total
                || null === $order_currency_code
                || null === $order_base_discount_amount)
            {
                $this->logger->critical('graphQL: Unable to fetch order data for Order ID: ' . $order_id);

                $properties = [
                    "error_message" => "Unable to fetch order data for Order ID: " . $order_id,
                    "file_path" => "model/Resolver/PlaceRazorpayOrder.php",
                    "exception_type" => null,
                    "notes" => "graphql: Unable to fetch order data for Order ID: " . $order_id,
                ];

                $this->trackPluginInstrumentation->rzpTrackDataLake('razorpay.std.graphql.placeorder.failed', $properties);

                return [
                    'success' => false,
                    'message' => 'graphQL: Unable to fetch order data for Order ID: ' . $order_id,
                ];
            }

            if (in_array($order_currency_code, static::THREE_DECIMAL_CURRENCIES) === true)
            {
                throw new \Exception($order_currency_code . " currency is not supported at the moment.");
            }

            $amount          = (int) (number_format($order_grand_total * 100, 0, ".", ""));
            $payment_action  = $this->scopeConfig->getValue('payment/razorpay/rzp_payment_action', $storeScope);
            $payment_capture = 1;
            if ($payment_action === 'authorize')
            {
                $payment_capture = 0;
            }

            $this->logger->info('graphQL: Data for Razorpay order , '
                . 'Amount:' . $amount . ', '
                . 'Receipt:' . $order_id . ', '
                . 'Currency:' . $order_currency_code . ', '
                . ' Payment Capture:' . $payment_capture . ','
                . 'Referrer: ' . $referrer);

            $razorpay_order = $this->rzp->order->create([
                'amount'          => $amount,
                'receipt'         => $order_id,
                'currency'        => $order_currency_code,
                'payment_capture' => $payment_capture,
                'app_offer'       => (($order_grand_total - $order_base_discount_amount) > 0) ? 1 : 0,
                'notes'           => [
                    'referrer'      => $referrer
                ],
            ]);

            if (null !== $razorpay_order && !empty($razorpay_order->id))
            {
                $this->logger->info('graphQL: Razorpay Order ID: ' . $razorpay_order->id);
                
                $new_order_status = $this->config->getNewOrderStatus();
                
                $orderModel = $this->_objectManager->get('Magento\Sales\Model\Order')->load($order_id, $this->order::INCREMENT_ID);

                $orderModel->setStatus($new_order_status)->save();

                $responseContent = [
                    'success'        => true,
                    'rzp_order_id'   => $razorpay_order->id,
                    'order_id'       => $order_id,
                    'amount'         => number_format((float) $order_grand_total, 2, ".", ""),
                    'currency'       => $order_currency_code,
                    'callback_token' => $this->orderAccessGuard->issueCallbackToken($orderModel, $razorpay_order->id),
                    'message'        => 'Razorpay Order created successfully'
                ];
                
                $orderLink = $this->_objectManager->get('Razorpay\Magento\Model\OrderLink')
                            ->getCollection()
                            ->addFilter('order_id', $orderModel->getEntityId())
                            ->getFirstItem();
        
                $orderLink->setRzpOrderId($razorpay_order->id)
                            ->setOrderId($order->getEntityId())
                            ->save();
                return $responseContent;
            } else
            {
                $this->logger->critical('graphQL: Razorpay Order not generated. Something went wrong');

                return [
                    'success' => false,
                    'message' => "Razorpay Order not generated. Something went wrong",
                ];
            }
        } catch (GraphQlAuthorizationException $e)
        {
            $this->logger->critical('graphQL: Access denied: ' . $e->getMessage());

            $properties = [
                "error_message" => $e->getMessage(),
                "file_path" => "model/Resolver/PlaceRazorpayOrder.php",
                "exception_type" => get_class($e),
                "notes" => "graphql: caller does not own the order",
            ];

            $this->trackPluginInstrumentation->rzpTrackDataLake('razorpay.std.graphql.placeorder.denied', $properties);

            throw $e;
        } catch (\Magento\Framework\Exception\LocalizedException $e)
        {
            $this->logger->critical('graphQL: Refused: ' . $e->getMessage());

            throw new GraphQlInputException(__($e->getMessage()));
        } catch (\Razorpay\Api\Errors\Error $e)
        {
            $this->logger->critical('graphQL: Razorpay API Error: ' . $e->getMessage());

            $properties = [
                "error_message" => $e->getMessage(),
                "file_path" => "model/Resolver/PlaceRazorpayOrder.php",
                "exception_type" => get_class($e),
                "notes" => "graphql: Razorpay API failed to create order",
            ];

            $this->trackPluginInstrumentation->rzpTrackDataLake('razorpay.std.graphql.placeorder.failed', $properties);

            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        } catch (\Exception $e)
        {
            $this->logger->critical('graphQL: Exception: ' . $e->getMessage());

            $properties = [
                "error_message" => $e->getMessage(),
                "file_path" => "model/Resolver/PlaceRazorpayOrder.php",
                "exception_type" => get_class($e),
                "notes" => "graphql: Exception: " . $e->getMessage(),
            ];

            $this->trackPluginInstrumentation->rzpTrackDataLake('razorpay.std.graphql.placeorder.failed', $properties);

            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Whether a Razorpay order already linked to this Magento order can still
     * be paid for this cart: it must be in a payable status and its amount
     * must match what PaymentGuard will later compare against the grand total.
     *
     * A fetch failure is treated as not reusable, so the caller falls through
     * to minting a new order rather than handing back an unverified one.
     *
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     * @param string $rzpOrderId
     * @return bool
     */
    private function isReusableRazorpayOrder($order, string $rzpOrderId): bool
    {
        try
        {
            $rzpOrder = $this->rzp->order->fetch($rzpOrderId);
        }
        catch (\Exception $e)
        {
            $this->logger->critical(
                'graphQL: could not fetch linked Razorpay order ' . $rzpOrderId
                . ': ' . $e->getMessage()
            );

            return false;
        }

        $status = isset($rzpOrder['status']) ? strtolower((string) $rzpOrder['status']) : '';

        // Only an order that was neither paid nor cancelled can be reused.
        if (in_array($status, ['created', 'attempted'], true) === false)
        {
            return false;
        }

        $rzpAmount      = isset($rzpOrder['amount']) ? (int) $rzpOrder['amount'] : 0;
        $expectedAmount = (int) round(((float) $order->getGrandTotal()) * 100);

        return $rzpAmount === $expectedAmount;
    }
}
