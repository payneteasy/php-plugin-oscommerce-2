<?php

namespace PaynetEasy\PaynetEasyApi;

require_once DIR_FS_CATALOG . 'vendor/autoload.php';
require_once __DIR__ . '/paynet_status_timeout_client.php';

use order                                   as OsCommerceOrder;

use PaynetEasy\PaynetEasyApi\PaymentData\PaymentTransaction;
use PaynetEasy\PaynetEasyApi\PaymentData\Payment;
use PaynetEasy\PaynetEasyApi\PaymentData\Customer;
use PaynetEasy\PaynetEasyApi\PaymentData\BillingAddress;

use PaynetEasy\PaynetEasyApi\Util\Validator;
use PaynetEasy\PaynetEasyApi\PaymentData\QueryConfig;
use PaynetEasy\PaynetEasyApi\Transport\CallbackResponse;

use PaynetEasy\PaynetEasyApi\PaymentProcessor;

/**
 * Aggregate for payment by Paynet
 */
class PaynetPaymentAggregate
{
    /**
     * Order processor instance.
     * For lazy loading use PaynetEasyFormAggregate::get_order_processor()
     *
     * @see PaynetEasyFormAggregate::get_payment_processor()
     *
     * @var \PaynetEasy\PaynetEasyApi\PaymentProcessor
     */
    protected $_payment_procesor;

    /**
     * Starts order processing.
     * Method executes query to PaynetEasy gateway and returns response from gateway.
     * After that user must be redirected to the Response::getRedirectUrl()
     *
     * @param       order           $oscommerce_order                   OsCommerce order
     * @param       string          $return_url                         Url for order processing after payment
     *
     * @return      \PaynetEasy\PaynetEasyApi\Transport\Response               Gateway response object
     */
    public function start_sale(OsCommerceOrder $oscommerce_order, $return_url)
    {
        $paynet_transaction = $this->get_paynet_transaction($oscommerce_order, $return_url);

        return $this
            ->get_payment_processor()
            ->executeQuery('sale-form', $paynet_transaction);
    }

    /**
     *
     * @param       order           $oscommerce_order                   OsCommerce order
     * @param       array           $callback_data                      Callback data from paynet
     * @param       boolean         $customer_return                    The customer comes back from the payment form
     *
     * @return      \PaynetEasy\PaynetEasyApi\Transport\CallbackResponse       Callback object
     */
    public function finish_sale(OsCommerceOrder $oscommerce_order, array $callback_data, $customer_return = false)
    {
        // Only the sale finishes the payment: a refund, chargeback or cancel notification is not
        // its result, whatever its status is
        $type = isset($callback_data['type']) ? strtolower(trim((string) $callback_data['type'])) : '';
        if ($type !== '' && $type !== 'sale')
        {
            throw new \PaynetEasy\PaynetEasyApi\Exception\ValidationException('A notification of another operation is not a payment result');
        }

        $paynet_transaction = $this->get_paynet_transaction($oscommerce_order);
        $paynet_transaction->setStatus(PaymentTransaction::STATUS_PROCESSING);

        // The customer may come back while the payment is still processing (3-D Secure,
        // bank processing): such a return leaves the order as it is. A server callback
        // always has a final status.
        return $this
            ->get_payment_processor()
            ->setCustomerReturnProcessingAllowed((bool) $customer_return)
            ->processCustomerReturn(new CallbackResponse($callback_data), $paynet_transaction);
    }

    /**
     * True, if the request carries the gateway signature for this order: the status, the payment
     * id and the order id are signed with the key of the shop. A request without it is not
     * from the gateway.
     *
     * @param       integer     $order_id           Order id of the address
     * @param       array       $callback_data      Request fields
     *
     * @return      boolean
     */
    public function is_signed_request($order_id, array $callback_data)
    {
        try
        {
            $response = new CallbackResponse($callback_data);
            $key      = self::signing_key();
            $control  = (string) $response->getControlCode();

            return  $key !== ''
                &&  (int) $order_id > 0
                &&  (string) $response->getPaymentClientId() === (string) (int) $order_id
                &&  $control !== ''
                &&  hash_equals(sha1($response->getStatus() . $response->getPaymentPaynetId() .
                                     $response->getPaymentClientId() . $key), $control);
        }
        catch (\Exception $e)
        {
            return false;
        }
    }

    /**
     * Return token of the order: the first 32 hex digits of HMAC-SHA256("return:" + order id)
     * with the signing key. Nothing is stored; a new signing key makes old tokens invalid.
     * Empty when the key is not set.
     *
     * @param       integer     $order_id           Order id
     *
     * @return      string
     */
    public function return_token($order_id)
    {
        $key = self::signing_key();

        return $key !== '' && (int) $order_id > 0
             ? substr(hash_hmac('sha256', 'return:' . (int) $order_id, $key), 0, 32)
             : '';
    }

    /**
     * True, if the token is the return token of the order
     *
     * @param       integer     $order_id           Order id
     * @param       string      $token              Token of the request
     *
     * @return      boolean
     */
    public function is_return_token_valid($order_id, $token)
    {
        $expected = $this->return_token($order_id);

        return  $expected !== ''
            &&  is_string($token)
            &&  preg_match('/^[0-9a-f]{32}$/', $token) === 1
            &&  hash_equals($expected, $token);
    }

    /**
     * The signing key of the module settings, empty when it is not set
     *
     * @return      string
     */
    protected static function signing_key()
    {
        return defined('MODULE_PAYMENT_PAYNETEASYFORM_SIGNING_KEY') ? (string) MODULE_PAYMENT_PAYNETEASYFORM_SIGNING_KEY : '';
    }

    /**
     * True, if the signed request could not be processed now and the result may still come:
     * the status request failed or the gateway does not confirm the approval yet. Data that
     * do not match the payment are final.
     *
     * @param       \Throwable     $exception
     *
     * @return      boolean
     */
    public function is_temporary_failure(\Throwable $exception)
    {
        // A failure of the database (PHP 8.1+ throws it): the result may still be recorded
        if ($exception instanceof \mysqli_sql_exception || $exception instanceof \PDOException)
        {
            return true;
        }

        if (!$exception instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException)
        {
            // Not a check of the data: a failure of the shop or of the request
            return !$exception instanceof \PaynetEasy\PaynetEasyApi\Exception\ResponseException
                && !$exception instanceof \RuntimeException;
        }

        // The status request did not go through
        if ($exception->getPrevious() !== null)
        {
            return true;
        }

        // The gateway does not report the payment as approved yet. An error answer to the status
        // request lists all fields, the status among them: it is temporary too. A lost approval
        // costs more than a few repeated notifications.
        return (bool) preg_match('/not confirmed by the gateway: (.*, )?status(,|$)/', $exception->getMessage());
    }

    /**
     * Short text about the exception for the log: the class and the code. The message is added
     * only for the validation and request exceptions of the library, which name fields, not
     * values; it is masked anyway and cut to 300 characters. Other messages (the gateway error
     * text, the database, PHP) may hold customer data and are not logged.
     *
     * @param       \Throwable     $exception
     *
     * @return      string
     */
    public static function describe_exception(\Throwable $exception)
    {
        $text = get_class($exception) . ' (code ' . (int) $exception->getCode() . ')';

        if (   !$exception instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException
            && !$exception instanceof \PaynetEasy\PaynetEasyApi\Exception\RequestException)
        {
            return $text;
        }

        $message = preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $exception->getMessage());

        // Quoted parts, values of "key=value" and "key: value" pairs, e-mail addresses
        // and long numbers (card, phone) are hidden
        $message = preg_replace('/\'[^\']*\'|"[^"]*"/', "'***'", $message);
        $message = preg_replace('/([\w.\[\]-]+)(\s*[=:]\s*)(?!\'\*\*\*\')[^\s,;&]+/', '$1$2***', $message);
        $message = preg_replace('/[^\s@\'"]+@[^\s@\'"]+/', '***', $message);
        $message = preg_replace('/\d[\d -]{8,}\d/', '***', $message);

        $message = trim(preg_replace('/\s+/', ' ', $message));
        if (strlen($message) > 300)
        {
            $message = substr($message, 0, 300) . '...';
        }

        return $text . ($message !== '' ? ': ' . $message : '');
    }

    /**
     * Transform OsCommerce order to PaynetEasy order
     *
     * @param       order           $oscommerce_order       OsCommerce order
     * @param       string          $redirect_url           Url for final payment processing
     *
     * @return      PaymentTransaction                      PaynetEasy transaction
     */
    protected function get_paynet_transaction(OsCommerceOrder $oscommerce_order, $redirect_url = null)
    {
        $oscommerce_customer    = $oscommerce_order->customer;

        $paynet_transaction     = new PaymentTransaction;
        $paynet_address         = new BillingAddress;
        $paynet_payment         = new Payment;
        $paynet_customer        = new Customer;
        $query_config           = new QueryConfig;

        // An order loaded from the database has the state name only, no country or zone id
        $state_code = isset($oscommerce_customer['country']['id'], $oscommerce_customer['zone_id'])
                    ? tep_get_zone_code($oscommerce_customer['country']['id'],
                                        $oscommerce_customer['zone_id'],
                                        $oscommerce_customer['state'])
                    : (isset($oscommerce_customer['state']) ? (string) $oscommerce_customer['state'] : '');

        // City and street up to 50 characters, postcode up to 10, the phone in the form
        // the gateway takes: the limits of the gateway
        $paynet_address
            ->setCountry($oscommerce_customer['country']['iso_code_2'])
            ->setCity(self::cut($oscommerce_customer['city'], 50))
            ->setFirstLine(self::cut($oscommerce_customer['street_address'], 50))
            ->setZipCode(self::cut($oscommerce_customer['postcode'], 10))
            ->setPhone(self::gateway_phone($oscommerce_customer['telephone']))
        ;

        // The gateway accepts only US and Canada state codes
        if (Validator::validateByRule($state_code, Validator::STATE, false))
        {
            $paynet_address->setState($state_code);
        }

        // An order loaded from the database has the full name only
        $names = self::customer_names($oscommerce_customer);

        $paynet_customer
            ->setEmail($oscommerce_customer['email_address'])
            ->setFirstName(self::cut($names[0], 50))
            ->setLastName(self::cut($names[1], 50))
            ->setIpAddress(tep_get_ip_address())
        ;

        $paynet_payment
            ->setClientId($oscommerce_order->info['order_id'])
            ->setDescription($this->get_paynet_order_description($oscommerce_order))
            ->setAmount(isset($oscommerce_order->info['paynet_amount'])
                        ? $oscommerce_order->info['paynet_amount']
                        : $this->get_order_amount($oscommerce_order))
            ->setCurrency($oscommerce_order->info['currency'])
            ->setCustomer($paynet_customer)
            ->setBillingAddress($paynet_address)
        ;

        if (isset ($oscommerce_order->info['paynet_order_id']))
        {
            $paynet_payment->setPaynetId($oscommerce_order->info['paynet_order_id']);
        }

        $query_config
            ->setEndPoint((int) MODULE_PAYMENT_PAYNETEASYFORM_END_POINT)
            ->setLogin(MODULE_PAYMENT_PAYNETEASYFORM_LOGIN)
            ->setSigningKey(MODULE_PAYMENT_PAYNETEASYFORM_SIGNING_KEY)
            ->setGatewayMode(MODULE_PAYMENT_PAYNETEASYFORM_GATEWAY_MODE)
            ->setGatewayUrlSandbox(MODULE_PAYMENT_PAYNETEASYFORM_SANDBOX_GATEWAY)
            ->setGatewayUrlProduction(MODULE_PAYMENT_PAYNETEASYFORM_PRODUCTION_GATEWAY)
        ;

        if (Validator::validateByRule($redirect_url, Validator::URL, false))
        {
            $query_config
                ->setRedirectUrl($redirect_url)
                // The gateway's own notification is answered at once, without a redirect
                ->setCallbackUrl($redirect_url . (strpos($redirect_url, '?') === false ? '?' : '&') . 'callback=1')
            ;
        }

        $paynet_transaction
            ->setPayment($paynet_payment)
            ->setQueryConfig($query_config)
        ;

        return $paynet_transaction;
    }

    /**
     * First and last name of the customer: the fields of the checkout order,
     * or the full name of an order loaded from the database
     *
     * @param       array       $customer       Customer of the order
     *
     * @return      array                       [first name, last name]
     */
    public static function customer_names(array $customer)
    {
        if (isset($customer['firstname']) || isset($customer['lastname']))
        {
            return array((string) (isset($customer['firstname']) ? $customer['firstname'] : ''),
                         (string) (isset($customer['lastname'])  ? $customer['lastname']  : ''));
        }

        $parts = preg_split('/\s+/', trim(isset($customer['name']) ? (string) $customer['name'] : ''), 2);

        return array((string) $parts[0], isset($parts[1]) ? (string) $parts[1] : '');
    }

    /**
     * The phone in the form the gateway takes (6-15 characters), or an empty string
     *
     * @param       string      $phone      Phone of the customer
     *
     * @return      string
     */
    public static function gateway_phone($phone)
    {
        $phone  = trim((string) $phone);
        $digits = preg_replace('/\D+/', '', $phone);
        $phone  = ($digits !== '' && strpos($phone, '+') === 0 ? '+' : '') . $digits;

        return strlen($phone) >= 6 && strlen($phone) <= 15 ? $phone : '';
    }

    /**
     * The text cut to the given number of characters
     *
     * @param       string      $text
     * @param       integer     $length
     *
     * @return      string
     */
    public static function cut($text, $length)
    {
        $text = trim((string) $text);

        return function_exists('mb_substr') ? mb_substr($text, 0, $length, 'UTF-8') : substr($text, 0, $length);
    }

    /**
     * Order total in the order currency.
     * osCommerce stores the total in the default currency.
     *
     * @param       OsCommerceOrder     $oscommerce_order       Order
     *
     * @return      string
     */
    public function get_order_amount(OsCommerceOrder $oscommerce_order)
    {
        $rate = isset($oscommerce_order->info['currency_value']) && (float) $oscommerce_order->info['currency_value'] > 0
              ? (float) $oscommerce_order->info['currency_value']
              : 1.0;

        // As many decimals as the currency has (none for JPY), but not more than two:
        // the request signature uses the amount multiplied by 100
        $code     = isset($oscommerce_order->info['currency']) ? $oscommerce_order->info['currency'] : '';
        $decimals = 2;
        if (isset($GLOBALS['currencies']->currencies[$code]['decimal_places']))
        {
            $decimals = min(2, max(0, (int) $GLOBALS['currencies']->currencies[$code]['decimal_places']));
        }

        return number_format(round((float) $oscommerce_order->info['total'] * $rate, $decimals), $decimals, '.', '');
    }

    /**
     * Get PaynetEasy order description
     *
     * @param           order           $oscommerce_order       OsCommerce order
     *
     * @return          string
     */
    protected function get_paynet_order_description(OsCommerceOrder $oscommerce_order)
    {
        return MODULE_PAYMENT_PAYNETEASYFORM_SHOPPING_IN . ': ' . STORE_NAME . '; ' .
               MODULE_PAYMENT_PAYNETEASYFORM_CLIENT_ORDER_ID . ': ' . $oscommerce_order->info['order_id'];
    }

    /**
     * Get service for order processing
     *
     * @return      \PaynetEasy\PaynetEasyApi\PaymentProcessor
     */
    protected function get_payment_processor()
    {
        if (!$this->_payment_procesor)
        {
            $this->_payment_procesor = new PaymentProcessor;

            // Short timeouts for the status request, which runs under the order lock
            $this->_payment_procesor->setGatewayClient(new PaynetStatusTimeoutClient);
        }

        return $this->_payment_procesor;
    }
}