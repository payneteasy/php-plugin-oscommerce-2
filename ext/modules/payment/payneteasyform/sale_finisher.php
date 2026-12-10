<?php

namespace PaynetEasy\PaynetEasyApi;

/*
 * The gateway returns the customer with a cross-site POST, which carries no
 * SameSite=Lax shop cookie: the shop would start a new session and the customer
 * would lose the login and the cart. Re-issue the request as a GET to this URL
 * before the shop starts a session. Only the fields that are checked go to the
 * query: the other gateway fields (card and customer data) are not needed.
 */
// The notification of the gateway itself has its own address (callback=1): it is
// processed at once and answered with a short text, because the gateway may
// not follow a redirect.
$is_server_callback = isset($_GET['callback']) && $_GET['callback'] === '1';

// The gateway fields of the request, from the query and the posted form only
// ($_REQUEST may also contain cookies)
$gateway_fields = array();
$request = array_merge($_GET, $_POST);
foreach (array('order_id', 'status', 'orderid', 'paynet-order-id', 'client_orderid', 'merchant_order',
               'merchant-order-id', 'control', 'merchant_control', 'amount') as $field)
{
    if (isset($request[$field]) && is_scalar($request[$field]))
    {
        $gateway_fields[$field] = substr((string) $request[$field], 0, 255);
    }
}

if (!$is_server_callback && isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST))
{
    // The address carries the signed fields: it is not kept or passed on
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('Location: ' . $_SERVER['SCRIPT_NAME'] . '?' . http_build_query($gateway_fields), true, 303);
    exit;
}

chdir('../../../../');

require_once 'includes/application_top.php';
require_once DIR_WS_CLASSES . 'order.php';
require_once DIR_WS_LANGUAGES . $GLOBALS['language'] . '/' . FILENAME_CHECKOUT_PROCESS;
require_once DIR_WS_LANGUAGES . $GLOBALS['language'] . '/modules/payment/payneteasyform.php';

use order as OsCommerceOrder;

class SaleFinisher
{
    /**
     * Aggregate for different database operations for order
     * For lazy load use SaleFinisher::get_database_aggregate()
     *
     * @see SaleFinisher::get_database_aggregate()
     *
     * @var \PaynetEasy\PaynetEasyApi\PaynetDatabaseAggregate
     */
    protected $_database_aggregate;

    /**
     * Aggregate for payment by Paynet
     * For lazy load use SaleFinisher::get_payment_aggregate()
     *
     * @see SaleFinisher::get_payment_aggregate()
     *
     * @var \PaynetEasy\PaynetEasyApi\PaynetPaymentAggregate
     */
    protected $_payment_aggregate;

    /**
     * Aggregate for customer notifying after order changing
     * For lazy load use SaleFinisher::get_mailer_aggregate()
     *
     * @see SaleFinisher::get_mailer_aggregate()
     *
     * @var \PaynetEasy\PaynetEasyApi\PaynetMailerAggregate
     */
    protected $_mailer_aggregate;

    /**
     * Name of the database lock held for the order, null if not held
     *
     * @var string|null
     */
    protected $_lock_name;

    /**
     * True for the notification of the gateway itself: it gets a short text answer
     *
     * @var boolean
     */
    protected $_is_server_callback = false;

    /**
     * Finish sale and redirect customer to payment result page
     *
     * @param       integer     $order_id           Order id to start sale
     */
    public function finish_sale($order_id, array $callback_data, $is_server_callback = false)
    {
        $order_id = (int) $order_id;
        $this->_is_server_callback = (bool) $is_server_callback;

        // The customer return and the gateway callback may come at the same time:
        // the order is checked and updated by one request at a time.
        // The lock is released before every redirect.
        if (!$this->lock_order($order_id))
        {
            error_log('PaynetEasy: order ' . $order_id . ' is being processed by another request');
            $this->error_redirect();
        }

        $status   = $this->get_order_status_id($order_id);

        // Only an order waiting for payment changes its state
        if (!$this->is_awaiting_payment($status))
        {
            if ($status === (int) MODULE_PAYMENT_PAYNETEASYFORM_SUCCESS_PAYMENT_ORDER_STATUS)
            {
                // The order may have been paid by the server callback: the cart of the
                // returning customer is cleared here
                if (!$this->_is_server_callback && $this->is_order_of_session_customer($order_id))
                {
                    try
                    {
                        $this->clear_cart($this->get_order($order_id));
                    }
                    catch (\Exception $e)
                    {
                        $this->log_exception($e, $order_id);
                    }
                }

                $this->success_redirect();
            }

            // An approved payment of an order processed further (cancelled or changed by the
            // merchant while the customer paid) is not lost: the order gets a note
            if ($status !== null)
            {
                $this->note_unexpected_payment($order_id, $status, $callback_data);
            }

            // A notification for an order that already has its result needs no repeat
            $this->error_redirect($this->_is_server_callback && $status !== null ? 'declined' : 'technical');
        }

        $order = $this->get_order($order_id);

        try
        {
            // Only the payment started for this order by this module can finish it
            if (empty($order->info['paynet_order_id']))
            {
                throw new \RuntimeException('No payment was started for order ' . $order_id);
            }

            $response = $this
                ->get_payment_aggregate()
                ->finish_sale($order, $callback_data);
            ;
        }
        catch (\Throwable $e)
        {
            // Invalid data: the order is not changed
            $this->log_exception($e, $order_id);
            $this->error_redirect();
        }

        if ($response->isApproved())
        {
            $this->approve_order($order);
            $this->success_redirect();
        }
        else
        {
            $message = MODULE_PAYMENT_PAYNETEASYFORM_DECLINED;

            $this->cancel_order($order, $message);
            $this->error_redirect('declined');
        }
    }

    /**
     * Adds a note to an order that does not wait for its payment when the request is
     * a checked approval of its payment. Invalid data adds nothing.
     *
     * @param       integer     $order_id       Order id
     * @param       integer     $status         Current order status
     * @param       array       $callback_data  Gateway fields of the request
     */
    protected function note_unexpected_payment($order_id, $status, array $callback_data)
    {
        // The paid order needs no note about its own payment
        if (   !isset($callback_data['status']) || $callback_data['status'] !== 'approved'
            || $status === (int) MODULE_PAYMENT_PAYNETEASYFORM_SUCCESS_PAYMENT_ORDER_STATUS)
        {
            return;
        }

        try
        {
            $order = $this->get_order($order_id);
            if (empty($order->info['paynet_order_id']))
            {
                return;
            }

            $response = $this
                ->get_payment_aggregate()
                ->finish_sale($order, $callback_data)
            ;
        }
        catch (\Throwable $e)
        {
            return;
        }

        if (!$response || !$response->isApproved())
        {
            return;
        }

        $payment = preg_replace('/[^0-9]/', '', (string) $order->info['paynet_order_id']);

        $this
            ->get_database_aggregate()
            ->add_order_note($order_id, $status, 'PaynetEasy: payment ' . $payment . ' was approved, but the order had already been processed. The order status was not changed, check the payment.')
        ;
    }

    /**
     * Take the database lock of the order, wait for it up to 15 seconds
     *
     * @param       integer     $order_id       Order id
     *
     * @return      boolean                     False, if another request holds the lock
     */
    protected function lock_order($order_id)
    {
        $name = substr(DB_DATABASE, 0, 30) . '.payneteasyform_order_' . (int) $order_id;

        $row = tep_db_fetch_array(tep_db_query(
            "select get_lock('" . tep_db_input($name) . "', 15) as locked"
        ));

        if (!$row || (int) $row['locked'] !== 1)
        {
            return false;
        }

        $this->_lock_name = $name;

        return true;
    }

    /**
     * Release the database lock of the order, if it is held
     */
    protected function unlock_order()
    {
        if ($this->_lock_name !== null)
        {
            tep_db_query("select release_lock('" . tep_db_input($this->_lock_name) . "')");
            $this->_lock_name = null;
        }
    }

    /**
     * Get current order status id, null if the order does not exist
     *
     * @param       integer     $order_id       Order id
     *
     * @return      integer|null
     */
    protected function get_order_status_id($order_id)
    {
        $row = tep_db_fetch_array(tep_db_query(
            "select orders_status from " . TABLE_ORDERS . " where orders_id = '" . (int) $order_id . "'"
        ));

        return $row ? (int) $row['orders_status'] : null;
    }

    /**
     * True, if the order has the status it was created with
     * and has not got a payment result yet
     *
     * @param       integer|null    $status     Order status id
     *
     * @return      boolean
     */
    protected function is_awaiting_payment($status)
    {
        return     $status !== null
                && $status === (int) DEFAULT_ORDERS_STATUS_ID
                && $status !== (int) MODULE_PAYMENT_PAYNETEASYFORM_SUCCESS_PAYMENT_ORDER_STATUS
                && $status !== (int) MODULE_PAYMENT_PAYNETEASYFORM_ERROR_PAYMENT_ORDER_STATUS;
    }

    /**
     * Get order by order ID
     *
     * @param       integer     $order_id       Order id
     *
     * @return      order                       Order object
     */
    protected function get_order($order_id)
    {
        $order = new OsCommerceOrder((int) $order_id);
        $order->info['order_id'] = $order_id;

        // The payment id and the amount are taken from the database, not from
        // the request: the request is compared with them
        $payment = $this
            ->get_database_aggregate()
            ->select_payment($order_id)
        ;

        if ($payment)
        {
            $order->info['paynet_order_id'] = $payment['paynet_order_id'];
            $order->info['paynet_amount']   = $payment['amount'];
            $order->info['currency']        = $payment['currency'];
        }

        return $order;
    }

    /**
     * Cancel order
     *
     * @param       order       $order              Order
     * @param       string      $message            Error message
     */
    protected function cancel_order(OsCommerceOrder $order,
                                    $message = MODULE_PAYMENT_PAYNETEASYFORM_TECHNICAL_ERROR)
    {
        $order->info['order_status']    = MODULE_PAYMENT_PAYNETEASYFORM_ERROR_PAYMENT_ORDER_STATUS;
        $order->info['comments']        = $message;

        $this
            ->get_database_aggregate()
            ->update_order_status($order)
        ;

        $this
            ->get_mailer_aggregate()
            ->send_order_update_email($order)
        ;
    }

    /**
     * Approves order
     *
     * @param       order       $order              Order
     */
    protected function approve_order(OsCommerceOrder $order)
    {
        $order->info['order_status']    = MODULE_PAYMENT_PAYNETEASYFORM_SUCCESS_PAYMENT_ORDER_STATUS;
        $order->info['comments']        = MODULE_PAYMENT_PAYNETEASYFORM_APPROVED;

        $this
            ->get_database_aggregate()
            ->update_order_status($order)
        ;

        $this
            ->get_mailer_aggregate()
            ->send_order_update_email($order)
        ;

        $this->clear_cart($order);
    }

    /**
     * Redirect customer to payment result page with error message
     *
     * @param       string      $error_code         Error code: 'technical' or 'declined'
     */
    protected function error_redirect($error_code = 'technical')
    {
        $this->unlock_order();

        if ($this->_is_server_callback)
        {
            // A declined payment is a processed notification too
            if ($error_code !== 'declined')
            {
                header('HTTP/1.1 400 Bad Request');
            }
            echo $error_code === 'declined' ? 'OK' : 'ERROR';
            exit;
        }

        $params  = 'payment_error=payneteasyform&error=' . urlencode($error_code);
        tep_redirect(tep_href_link(FILENAME_CHECKOUT_PAYMENT, $params, 'SSL'));
    }

    /**
     * Redirect customer to payment result page with success message
     */
    protected function success_redirect()
    {
        $this->unlock_order();

        if ($this->_is_server_callback)
        {
            echo 'OK';
            exit;
        }

        tep_redirect(tep_href_link(FILENAME_CHECKOUT_SUCCESS, '', 'SSL'));
    }

    /**
     * Method clears shopping cart of the order customer
     *
     * The gateway returns the customer with a cross-site POST,
     * which may come without the shop session: the saved cart is cleared too.
     *
     * @param       order       $order              Order
     */
    /**
     * True, if the order belongs to the customer of the current session
     *
     * @param       integer     $order_id       Order id
     *
     * @return      boolean
     */
    protected function is_order_of_session_customer($order_id)
    {
        if (!tep_session_is_registered('customer_id') || empty($GLOBALS['customer_id']))
        {
            return false;
        }

        $row = tep_db_fetch_array(tep_db_query(
            "select customers_id from " . TABLE_ORDERS . " where orders_id = '" . (int) $order_id . "'"
        ));

        return !empty($row['customers_id']) && (int) $row['customers_id'] === (int) $GLOBALS['customer_id'];
    }

    protected function clear_cart(OsCommerceOrder $order)
    {
        $row = tep_db_fetch_array(tep_db_query(
            "select customers_id from " . TABLE_ORDERS . " where orders_id = '" . (int) $order->info['order_id'] . "'"
        ));

        if (!empty($row['customers_id']))
        {
            tep_db_query("delete from " . TABLE_CUSTOMERS_BASKET . " where customers_id = '" . (int) $row['customers_id'] . "'");
            tep_db_query("delete from " . TABLE_CUSTOMERS_BASKET_ATTRIBUTES . " where customers_id = '" . (int) $row['customers_id'] . "'");
        }

        $GLOBALS['cart']->reset(true);

        tep_session_unregister('sendto');
        tep_session_unregister('billto');
        tep_session_unregister('shipping');
        tep_session_unregister('payment');
        tep_session_unregister('comments');
    }

    /**
     * Log exception message
     *
     * @param       Exception       $error      Exception to log
     * @param       integer         $order_id   Order the request is for, 0 if not known
     */
    protected function log_exception(\Throwable $error, $order_id = 0)
    {
        // The catalog has no logger class: write to the PHP error log
        // Only the class and the code: the message can hold customer data
        error_log('PaynetEasy: ' . get_class($error) . ' (code ' . (int) $error->getCode() . ')' . ($order_id ? ', order ' . (int) $order_id : ''));
    }

    /**
     * Get aggregate for different database operations for order
     *
     * @return      \PaynetEasy\PaynetEasyApi\PaynetDatabaseAggregate
     */
    protected function get_database_aggregate()
    {
        if (!$this->_database_aggregate)
        {
            require_once DIR_FS_CATALOG . 'includes/modules/payment/payneteasyform/paynet_database_aggregate.php';
            $this->_database_aggregate = new PaynetDatabaseAggregate;
        }

        return $this->_database_aggregate;
    }

    /**
     * Get aggregate for payment by Paynet
     *
     * @return      \PaynetEasy\PaynetEasyApi\PaynetPaymentAggregate
     */
    protected function get_payment_aggregate()
    {
        if (!$this->_payment_aggregate)
        {
            require_once DIR_FS_CATALOG . 'includes/modules/payment/payneteasyform/paynet_payment_aggregate.php';
            $this->_payment_aggregate = new PaynetPaymentAggregate;
        }

        return $this->_payment_aggregate;
    }

    /**
     * Get aggregate for customer notifying after order changing
     *
     * @return      \PaynetEasy\PaynetEasyApi\PaynetMailerAggregate
     */
    protected function get_mailer_aggregate()
    {
        if (!$this->_mailer_aggregate)
        {
            require_once DIR_FS_CATALOG . 'includes/modules/payment/payneteasyform/paynet_mailer_aggregate.php';
            $this->_mailer_aggregate = new PaynetMailerAggregate;
        }

        return $this->_mailer_aggregate;
    }
}

$sale_finisher = new SaleFinisher;
$sale_finisher->finish_sale(isset($_GET['order_id']) ? $_GET['order_id'] : 0, $gateway_fields, $is_server_callback);