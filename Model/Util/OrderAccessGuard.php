<?php

declare(strict_types=1);

namespace Razorpay\Magento\Model\Util;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;
use Razorpay\Magento\Model\Config;
use Razorpay\Magento\Model\PaymentMethod;

/**
 * Single ownership guard for every route that accepts an order identifier
 * from the request.
 *
 * Order increment ids are sequential, so any handler that resolves an order
 * from a request parameter must prove the caller owns it. A caller owns an
 * order when at least one of these holds:
 *
 *   - it presents a valid signed callback token issued for that order
 *   - it is the order recorded as its own session's last real order
 *   - it presents the masked cart id of the order's quote (guest capability)
 *   - it is the logged-in customer the order belongs to
 */
class OrderAccessGuard
{
    /**
     * Lifetime of a callback token. Only needs to cover the redirect back
     * from the Razorpay hosted page.
     */
    const TOKEN_TTL = 3600;

    /**
     * @var Config
     */
    private $config;

    /**
     * @var CheckoutSession
     */
    private $checkoutSession;

    /**
     * @var MaskedQuoteIdToQuoteIdInterface
     */
    private $maskedQuoteIdToQuoteId;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    public function __construct(
        Config $config,
        CheckoutSession $checkoutSession,
        MaskedQuoteIdToQuoteIdInterface $maskedQuoteIdToQuoteId,
        StoreManagerInterface $storeManager
    ) {
        $this->config                 = $config;
        $this->checkoutSession        = $checkoutSession;
        $this->maskedQuoteIdToQuoteId = $maskedQuoteIdToQuoteId;
        $this->storeManager           = $storeManager;
    }

    /**
     * Issue a short-lived signed token binding an order to its callback URL.
     *
     * The hosted return can arrive cross-site without the session cookie, so
     * the token is what carries proof of ownership across that boundary.
     *
     * The Razorpay order id must be passed in by the caller. It is deliberately
     * NOT looked up here: both call sites mint the token before they write the
     * new id to the link row, so an internal lookup would sign a stale or empty
     * value and every hosted callback would fail verification.
     *
     * @param OrderInterface $order
     * @param string $rzpOrderId the Razorpay order id already saved, or about to be saved, to the link
     * @return string
     * @throws LocalizedException when the Razorpay order id is unknown
     */
    public function issueCallbackToken(OrderInterface $order, string $rzpOrderId): string
    {
        $rzpOrderId = trim($rzpOrderId);

        if ($rzpOrderId === '') {
            throw new LocalizedException(
                __('Cannot issue a callback token without a Razorpay order id.')
            );
        }

        $expiry  = time() + self::TOKEN_TTL;
        $payload = $this->tokenPayload($order, $rzpOrderId, $expiry);

        return $expiry . '.' . $this->sign($payload, $this->storeIdOf($order));
    }

    /**
     * Bind the token to the order's increment id and its Razorpay order id, so
     * it cannot be replayed against another order and cannot survive a re-point
     * of the link row to a different Razorpay order.
     *
     * @param OrderInterface $order
     * @param string $rzpOrderId
     * @param string|int $expiry
     * @return string
     */
    private function tokenPayload(OrderInterface $order, string $rzpOrderId, $expiry): string
    {
        return $order->getIncrementId()
            . '|' . $rzpOrderId
            . '|' . $expiry;
    }

    /**
     * Constant-time verification of a callback token.
     *
     * Fails closed when the Razorpay order id is empty, so a token signed with
     * an empty component can never validate against an order whose link is
     * also empty.
     *
     * @param OrderInterface $order
     * @param string|null $rzpOrderId
     * @param string|null $token
     * @return bool
     */
    public function hasValidToken(OrderInterface $order, ?string $rzpOrderId, ?string $token): bool
    {
        if (empty($token) === true || substr_count($token, '.') !== 1) {
            return false;
        }

        $rzpOrderId = trim((string) $rzpOrderId);

        if ($rzpOrderId === '') {
            return false;
        }

        list($expiry, $signature) = explode('.', $token, 2);

        if (ctype_digit($expiry) === false || (int) $expiry < time()) {
            return false;
        }

        try {
            $expected = $this->sign(
                $this->tokenPayload($order, $rzpOrderId, $expiry),
                $this->storeIdOf($order)
            );
        } catch (LocalizedException $e) {
            // No configured secret: verification cannot succeed, and a missing
            // key must never be treated as an empty key that matches.
            return false;
        }

        return hash_equals($expected, $signature);
    }

    /**
     * Whether the caller owns the order, by any accepted proof.
     *
     * @param OrderInterface $order
     * @param int|null $customerId
     * @param string|null $maskedCartId resolved from the request, if supplied
     * @param string|null $token
     * @param string|null $rzpOrderId the order's linked Razorpay order id, for token verification
     * @return bool
     */
    public function isOwner(
        OrderInterface $order,
        ?int $customerId,
        ?string $maskedCartId = null,
        ?string $token = null,
        ?string $rzpOrderId = null
    ): bool {
        if ($this->hasValidToken($order, $rzpOrderId, $token) === true) {
            return true;
        }

        if ($this->isSessionOrder($order) === true) {
            return true;
        }

        if (empty($maskedCartId) === false && $this->maskedCartMatches($maskedCartId, $order) === true) {
            return true;
        }

        $orderCustomerId = (int) $order->getCustomerId();

        // Guest orders (customer_id 0/null) have no customer to match, so they
        // are only reachable through the session, masked cart id or token above.
        if ($orderCustomerId > 0 && $customerId !== null && (int) $customerId === $orderCustomerId) {
            return true;
        }

        return false;
    }

    /**
     * Throwing wrapper around isOwner() for GraphQL resolvers, so the caller
     * gets a GraphQL authorization error rather than a swallowed message.
     *
     * @param OrderInterface $order
     * @param int|null $customerId
     * @param string|null $maskedCartId
     * @param string|null $token
     * @param string|null $rzpOrderId
     * @return void
     * @throws GraphQlAuthorizationException
     */
    public function assertOwnerForGraphQl(
        OrderInterface $order,
        ?int $customerId,
        ?string $maskedCartId = null,
        ?string $token = null,
        ?string $rzpOrderId = null
    ): void {
        if ($this->isOwner($order, $customerId, $maskedCartId, $token, $rzpOrderId) === false) {
            throw new GraphQlAuthorizationException(
                __('You are not authorized to access this order.')
            );
        }
    }

    /**
     * Throwing wrapper around isOwner(), for controllers.
     *
     * @param OrderInterface $order
     * @param int|null $customerId
     * @param string|null $maskedCartId
     * @param string|null $token
     * @param string|null $rzpOrderId
     * @return void
     * @throws LocalizedException
     */
    public function assertOwner(
        OrderInterface $order,
        ?int $customerId,
        ?string $maskedCartId = null,
        ?string $token = null,
        ?string $rzpOrderId = null
    ): void {
        if ($this->isOwner($order, $customerId, $maskedCartId, $token, $rzpOrderId) === false) {
            throw new LocalizedException(
                __('You are not authorized to access this order.')
            );
        }
    }

    /**
     * Every order-changing route requires the order to still be open and to
     * have been placed with this payment method.
     *
     * @param OrderInterface $order
     * @return void
     * @throws LocalizedException
     */
    public function assertPayable(OrderInterface $order): void
    {
        if ($order->getState() !== Order::STATE_NEW) {
            throw new LocalizedException(
                __('This order is no longer open for payment.')
            );
        }

        $payment = $order->getPayment();

        // Fail closed: an order with no payment record cannot be shown to have
        // been placed with this method, so it must not be treated as payable.
        if ($payment === null || $payment->getMethod() !== PaymentMethod::METHOD_CODE) {
            throw new LocalizedException(
                __('This order was not placed with Razorpay.')
            );
        }

        // A paid or invoiced order must never be re-opened for payment, even
        // when its state still reads new.
        $hasInvoices = method_exists($order, 'hasInvoices') ? $order->hasInvoices() : false;

        if ($hasInvoices === true || (float) $order->getTotalPaid() > 0) {
            throw new LocalizedException(
                __('This order is already paid.')
            );
        }
    }

    /**
     * An order may only be paid through the store it was placed on.
     *
     * @param OrderInterface $order
     * @param int $storeId
     * @return void
     * @throws LocalizedException
     */
    public function assertStore(OrderInterface $order, int $storeId): void
    {
        $orderStoreId = (int) $order->getStoreId();

        if ($orderStoreId <= 0 || $storeId <= 0) {
            return;
        }

        if ($orderStoreId === $storeId) {
            return;
        }

        // A store belongs to exactly one website, so compare websites rather
        // than store views. A GraphQL request without an explicit Store header
        // resolves to the default store view, and comparing store views would
        // refuse a legitimate order from another view of the same website.
        $orderWebsiteId = (int) $this->storeManager->getStore($orderStoreId)->getWebsiteId();
        $requestWebsiteId = (int) $this->storeManager->getStore($storeId)->getWebsiteId();

        if ($orderWebsiteId > 0
            && $requestWebsiteId > 0
            && $orderWebsiteId !== $requestWebsiteId) {
            throw new LocalizedException(
                __('This order belongs to a different website.')
            );
        }
    }

    /**
     * @param OrderInterface $order
     * @return bool
     */
    private function isSessionOrder(OrderInterface $order): bool
    {
        $sessionOrder = $this->checkoutSession->getLastRealOrder();

        if ($sessionOrder === null || $sessionOrder->getEntityId() === null) {
            return false;
        }

        return (int) $sessionOrder->getEntityId() === (int) $order->getEntityId();
    }

    /**
     * @param string $maskedCartId
     * @param OrderInterface $order
     * @return bool
     */
    private function maskedCartMatches(string $maskedCartId, OrderInterface $order): bool
    {
        try {
            $quoteId = (int) $this->maskedQuoteIdToQuoteId->execute($maskedCartId);
        } catch (\Exception $e) {
            return false;
        }

        return $quoteId > 0 && $quoteId === (int) $order->getQuoteId();
    }

    /**
     * The signing key is the Razorpay key secret, which is the same key used by
     * verifyPaymentSignature(). The versioned purpose prefix keeps this
     * construction from ever being confusable with that one if either payload
     * shape changes.
     *
     * @param string $payload
     * @return string
     */
    private function sign(string $payload, $storeId = null): string
    {
        return hash_hmac('sha256', 'v1|cb|' . $payload, $this->signingKey($storeId));
    }

    /**
     * The key secret, or a failure. An unset secret would otherwise sign with
     * an empty HMAC key, and two signatures made with no key would match each
     * other, so a token could be minted and accepted without a secret at all.
     *
     * The secret is resolved in the order's own store scope. The callback URL
     * carries no store code and resolves to the default store, so reading the
     * key in the current scope would make a token minted on one store
     * unverifiable on another whenever the secret is set per store.
     *
     * @param int|string|null $storeId
     * @return string
     * @throws LocalizedException
     */
    private function signingKey($storeId = null): string
    {
        $key = (string) $this->config->getConfigData(Config::KEY_PRIVATE_KEY, $storeId);

        if (trim($key) === '') {
            throw new LocalizedException(
                __('Razorpay key secret is not configured.')
            );
        }

        return $key;
    }

    /**
     * @param OrderInterface $order
     * @return int|null
     */
    private function storeIdOf(OrderInterface $order)
    {
        $storeId = (int) $order->getStoreId();

        return $storeId > 0 ? $storeId : null;
    }
}
