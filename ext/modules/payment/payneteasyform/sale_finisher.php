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
               'merchant-order-id', 'control', 'merchant_control', 'amount', 'type') as $field)
{
    if (isset($request[$field]) && is_scalar($request[$field]))
    {
        $gateway_fields[$field] = substr((string) $request[$field], 0, 255);
    }
}
// The operation is told only by the server notification: the return of the customer is the
// sale, whatever fields it carries
if (!$is_server_callback)
{
    unset($gateway_fields['type']);
}

// The return token of the order from the address built by the module: it is checked when the
// settings of the shop are loaded
$return_token = isset($_GET['rt']) && is_string($_GET['rt']) && preg_match('/^[0-9a-f]{32}$/', $_GET['rt']) === 1
              ? $_GET['rt']
              : '';

if (!$is_server_callback && isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST))
{
    // The same answer for any order number: nothing is read here
    $location_fields = $gateway_fields;
    if ($return_token !== '')
    {
        $location_fields['rt'] = $return_token;
    }

    // The address carries the signed fields: it is not kept or passed on
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('Location: ' . $_SERVER['SCRIPT_NAME'] . '?' . http_build_query($location_fields), true, 303);
    exit;
}

// A notification that is stopped before its answer (the database layer of the shop may end
// the script) is sent again by the gateway: the final answer code is set when it is known
if ($is_server_callback)
{
    http_response_code(503);
    header('Retry-After: 60');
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
     * True if the request carries the gateway signature for the order
     *
     * @var boolean
     */
    protected $_is_signed = false;

    /**
     * True if the browser request comes from the customer of the order: a valid return token
     * or the logged-in customer of the order
     *
     * @var boolean
     */
    protected $_is_owner = false;

    /**
     * A customer request asks the gateway at most once in this many seconds for the order;
     * the same gateway notification is processed at most once in this many seconds
     */
    const WINDOW_SECONDS = 3;

    /**
     * Times the page of a payment that is not finished opens itself again, every
     * WAIT_SECONDS seconds; then the customer sees that the result is not known yet
     */
    const MAX_WAIT_PAGES = 12;

    const WAIT_SECONDS = 10;

    /**
     * Note for the merchant about a payment with a result that is not known
     */
    const UNKNOWN_RESULT_NOTE = 'PaynetEasy: the result of the payment is not known yet. Check the payment in the PaynetEasy merchant interface.';

    /**
     * Finish sale and redirect customer to payment result page
     *
     * @param       integer     $order_id           Order id to start sale
     * @param       array       $callback_data      Gateway fields of the request
     * @param       boolean     $is_server_callback The notification of the gateway itself
     * @param       string      $return_token       Return token of the request, empty if none
     */
    public function finish_sale($order_id, array $callback_data, $is_server_callback = false, $return_token = '')
    {
        $order_id = (int) $order_id;
        $this->_is_server_callback = (bool) $is_server_callback;

        // The kind of the request is found before the order is locked or its status is read:
        // a request signed by the gateway for this order (the signature needs only the key of
        // the shop), the customer of the order (a valid return token, or the logged-in customer
        // of the order), or anyone else. Anyone else gets the same answer for any order number,
        // without a lock, a gateway request or a database write.
        $signature_valid = $order_id > 0
                        && $this->get_payment_aggregate()->is_signed_request($order_id, $callback_data);

        if ($this->_is_server_callback)
        {
            if (!$signature_valid)
            {
                $this->outsider_answer();
            }
        }
        else
        {
            $this->_is_owner = $order_id > 0
                            && (   $this->get_payment_aggregate()->is_return_token_valid($order_id, (string) $return_token)
                                || $this->is_order_of_session_customer($order_id));

            if (!$signature_valid && !$this->_is_owner)
            {
                $this->outsider_answer();
            }
        }

        if ($this->_is_server_callback)
        {
            // A signed notification is not limited by the window of the order, but the same
            // notification is processed at most once in the window: a repeat is asked to come later
            if (!$this->get_database_aggregate()->claim_window('n:' . sha1(strtolower(self::control_of($callback_data))),
                                                               self::WINDOW_SECONDS))
            {
                $this->callback_answer(503, 'RETRY', self::WINDOW_SECONDS);
            }
        }
        elseif (!$this->get_database_aggregate()->claim_window('o:' . $order_id, self::WINDOW_SECONDS))
        {
            // A customer request asks the gateway at most once in the window for the order:
            // within it the order is shown as it is, without its lock or a gateway request
            $this->window_page($order_id, $callback_data);
        }

        // A request with the signature of the gateway: a failure to process it now is
        // temporary and the result may still come
        $this->_is_signed = $signature_valid && $this->is_payment_of_order($order_id, $callback_data);

        // The customer return and the gateway callback may come at the same time:
        // the order is checked and updated by one request at a time.
        // The lock is released before every redirect.
        if (!$this->lock_order($order_id))
        {
            error_log('PaynetEasy: order ' . $order_id . ' is being processed by another request');
            $this->not_processed($order_id, $callback_data, $this->_is_signed);
        }

        $status   = $this->get_order_status_id($order_id);

        // A notification of the gateway about a refund, chargeback, cancel or void of the payment
        // of this order is not the result of the payment: the order is not changed, the merchant
        // gets a note. The type is not signed: only the server notification about the stored
        // payment of the order and a known operation are taken as such. Other types are refused
        // by the payment aggregate.
        $type = isset($callback_data['type']) ? strtolower(trim((string) $callback_data['type'])) : '';
        if (    $this->_is_server_callback && $this->_is_signed
            &&  in_array($type, array('reversal', 'chargeback', 'cancel', 'void'), true))
        {
            $this->note_other_operation($order_id, $type, $callback_data);
            $this->callback_answer(200, 'OK');
        }

        // The payment is not finished yet: the final notification comes later. The status is
        // compared as the library reads it (lowercase), the signature covers that value
        if (    $this->_is_server_callback && $this->_is_signed
            &&  isset($callback_data['status']) && strtolower((string) $callback_data['status']) === 'processing')
        {
            $this->callback_answer(200, 'OK');
        }

        // Only an order waiting for payment changes its state
        if (!$this->is_awaiting_payment($status))
        {
            if ($status === (int) MODULE_PAYMENT_PAYNETEASYFORM_SUCCESS_PAYMENT_ORDER_STATUS)
            {
                // The order may have been paid by the server callback: the cart of the
                // returning customer is cleared once, a later visit does not touch the cart
                if (!$this->_is_server_callback)
                {
                    $this->clear_checkout_cart($order_id);
                }

                $this->success_redirect();
            }

            // An approved payment of an order processed further (cancelled or changed by the
            // merchant while the customer paid) is not lost: the order gets a note
            $late_approval = $status !== null ? $this->note_unexpected_payment($order_id, $status, $callback_data) : false;

            // The approval of the payment that paid the order, the order was changed later
            if ($late_approval === 'paid')
            {
                if (!$this->_is_server_callback)
                {
                    $this->clear_checkout_cart($order_id);
                }
                $this->success_redirect();
            }

            // A notification for an order that already has its result needs no repeat, unless it
            // is an approval that can not be checked now: the gateway sends it again
            if ($this->_is_server_callback)
            {
                if ($late_approval === 'unknown')
                {
                    $this->not_processed($order_id, $callback_data, true);
                }
                $this->error_redirect($status !== null ? 'declined' : 'technical');
            }

            // An approval that can not be checked now: the customer waits, the check is repeated
            if ($late_approval === 'unknown')
            {
                $this->wait_page($order_id, $callback_data);
            }

            // The customer of a declined order sees the decline (only the customer of the order or
            // the gateway); the result of an order processed further by the merchant, or approved
            // after the decline, is checked by the shop
            if (    $status === (int) MODULE_PAYMENT_PAYNETEASYFORM_ERROR_PAYMENT_ORDER_STATUS && $late_approval === false
                &&  !$this->has_late_approval_note($order_id)
                &&  ($this->_is_signed || $this->_is_owner))
            {
                $this->error_redirect('declined');
            }

            $this->unknown_page($order_id, $this->_is_signed);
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
                ->finish_sale($order, $callback_data, !$this->_is_server_callback);
            ;
        }
        catch (\Throwable $e)
        {
            // Invalid data or a failure: the order is not changed
            $this->log_exception($e, $order_id);
            $this->not_processed($order_id, $callback_data,
                                 $this->_is_signed && $this->get_payment_aggregate()->is_temporary_failure($e));
            return;
        }

        // The customer came back before the payment was finished: the order waits for the result
        if ($response->isProcessing())
        {
            $this->wait_page($order_id, $callback_data);
        }

        // A failure to record the result: the gateway sends the notification again,
        // the customer waits for the result
        try
        {
            if ($response->isApproved())
            {
                $this->approve_order($order);
            }
            else
            {
                $this->cancel_order($order, MODULE_PAYMENT_PAYNETEASYFORM_DECLINED);
            }
        }
        catch (\Throwable $e)
        {
            $this->log_exception($e, $order_id);
            $this->not_processed($order_id, $callback_data, true);
        }

        if ($response->isApproved())
        {
            $this->success_redirect();
        }

        $this->error_redirect('declined');
    }

    /**
     * The request failed with an unexpected error: the gateway sends the notification again,
     * the customer sees that the result is not known yet
     *
     * @param       \Throwable      $error          Error
     * @param       integer         $order_id       Order id
     */
    public function fail(\Throwable $error, $order_id)
    {
        $this->log_exception($error, (int) $order_id);

        try
        {
            $this->unlock_order();
        }
        catch (\Throwable $e)
        {
            $this->_lock_name = null;
        }

        if ($this->_is_server_callback)
        {
            $this->callback_answer(503, 'RETRY');
        }

        try
        {
            $this->message_page(MODULE_PAYMENT_PAYNETEASYFORM_UNKNOWN);
        }
        catch (\Throwable $e)
        {
            header('Content-Type: text/plain; charset=UTF-8');
            echo MODULE_PAYMENT_PAYNETEASYFORM_UNKNOWN;
            exit;
        }
    }

    /**
     * Adds one note per payment, operation type and status about a signed notification of an
     * operation that is not the sale (refund, chargeback, cancel): the order is not changed
     *
     * @param       integer     $order_id       Order id
     * @param       string      $type           Operation type of the notification
     * @param       array       $callback_data  Gateway fields of the request
     */
    protected function note_other_operation($order_id, $type, array $callback_data)
    {
        $payment = isset($callback_data['orderid']) ? $callback_data['orderid']
                 : (isset($callback_data['paynet-order-id']) ? $callback_data['paynet-order-id'] : '');
        $payment = self::safe_value($payment);
        $type    = self::safe_value($type);
        $state   = self::safe_value(isset($callback_data['status']) ? $callback_data['status'] : '');

        // The operation type is not signed: the note only repeats what the notification says.
        // A repeat of the same notification adds nothing, another status adds its own note.
        $this
            ->get_database_aggregate()
            ->add_order_note($order_id, 0, 'PaynetEasy: a notification about payment ' . $payment .
                             " names the operation '" . $type . "' with status '" . ($state !== '' ? $state : 'unknown') . "'." .
                             ' The order was not changed; check the payment in the PaynetEasy merchant interface.')
        ;
    }

    /**
     * A gateway value for a note: letters, digits and dashes only, up to 32 characters
     *
     * @param       mixed       $value
     *
     * @return      string
     */
    protected static function safe_value($value)
    {
        return substr(preg_replace('/[^A-Za-z0-9-]/', '', is_scalar($value) ? (string) $value : ''), 0, 32);
    }

    /**
     * True if the private note of the module records that this payment approved the order
     *
     * @param       integer     $order_id       Order id
     * @param       string      $paynet_id      Payment id in the gateway
     *
     * @return      boolean
     */
    protected function is_paid_by_payment($order_id, $paynet_id)
    {
        $payment = self::safe_value($paynet_id);
        if ($payment === '')
        {
            return false;
        }

        $row = tep_db_fetch_array(tep_db_query(
            "select orders_status_history_id from " . TABLE_ORDERS_STATUS_HISTORY .
            " where orders_id = '" . (int) $order_id . "'" .
            " and orders_status_id = 0 and comments = '" . tep_db_input(self::approval_line($payment)) . "' limit 1"
        ));

        return !empty($row);
    }

    /**
     * The line of the order history that names the payment that approved the order
     *
     * @param       string      $payment        Payment id in the gateway (letters, digits, dashes)
     *
     * @return      string
     */
    protected static function approval_line($payment)
    {
        return 'PaynetEasy: payment ' . $payment . ' approved';
    }

    /**
     * Adds a note to an order that does not wait for its payment when the request is
     * a checked approval of its payment. Invalid data adds nothing.
     *
     * @param       integer     $order_id       Order id
     * @param       integer     $status         Current order status
     * @param       array       $callback_data  Gateway fields of the request
     *
     * @return      string|false                'approved' for a checked approval, 'unknown' for a signed
     *                                          approval that can not be checked now, 'paid' for a signed
     *                                          approval of the payment that paid the order, false otherwise
     */
    protected function note_unexpected_payment($order_id, $status, array $callback_data)
    {
        // The paid order needs no note about its own payment
        if (   !isset($callback_data['status']) || $callback_data['status'] !== 'approved'
            || $status === (int) MODULE_PAYMENT_PAYNETEASYFORM_SUCCESS_PAYMENT_ORDER_STATUS)
        {
            return false;
        }

        try
        {
            $order = $this->get_order($order_id);
            if (empty($order->info['paynet_order_id']))
            {
                return false;
            }

            // The payment that paid the order: the merchant changed the order later
            if ($this->_is_signed && $this->is_paid_by_payment($order_id, $order->info['paynet_order_id']))
            {
                return 'paid';
            }

            $response = $this
                ->get_payment_aggregate()
                ->finish_sale($order, $callback_data)
            ;
        }
        catch (\Throwable $e)
        {
            return $this->_is_signed && $this->get_payment_aggregate()->is_temporary_failure($e) ? 'unknown' : false;
        }

        if (!$response || !$response->isApproved())
        {
            return false;
        }

        $payment = preg_replace('/[^0-9]/', '', (string) $order->info['paynet_order_id']);

        try
        {
            $this
                ->get_database_aggregate()
                ->add_order_note($order_id, $status, 'PaynetEasy: payment ' . $payment . ' was approved, but the order had already been processed. The order status was not changed, check the payment.')
            ;
        }
        catch (\Throwable $e)
        {
            // The approval is not lost: the gateway sends the notification again
            $this->log_exception($e, $order_id);
            return $this->_is_signed ? 'unknown' : false;
        }

        return 'approved';
    }

    /**
     * True if the gateway approved a payment of the order after the order got its result:
     * the order history has the note about it
     *
     * @param       integer     $order_id       Order id
     *
     * @return      boolean
     */
    protected function has_late_approval_note($order_id)
    {
        $row = tep_db_fetch_array(tep_db_query(
            "select orders_status_history_id from " . TABLE_ORDERS_STATUS_HISTORY .
            " where orders_id = '" . (int) $order_id . "'" .
            " and comments like 'PaynetEasy: payment % was approved, but the order had already been processed%' limit 1"
        ));

        return !empty($row);
    }

    /**
     * True if the payment id of the request is the payment started for the order: the signed
     * ids are joined without a separator, so the signature alone does not name the payment
     *
     * @param       integer     $order_id           Order id
     * @param       array       $callback_data      Gateway fields of the request
     *
     * @return      boolean
     */
    protected function is_payment_of_order($order_id, array $callback_data)
    {
        // A failure of the database is not taken for another payment: it goes to the handler
        // of the request, the gateway sends the notification again
        $payment = $this->get_database_aggregate()->select_payment($order_id);

        $paynet_id = isset($callback_data['orderid']) ? $callback_data['orderid']
                   : (isset($callback_data['paynet-order-id']) ? $callback_data['paynet-order-id'] : '');

        return !empty($payment['paynet_order_id']) && (string) $payment['paynet_order_id'] === (string) $paynet_id;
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

        $this->send_update_email($order);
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

        // A private note names the payment that paid the order: a repeated approval of it is not
        // taken for another payment (the customer does not see the note)
        $payment = self::safe_value($order->info['paynet_order_id']);
        if ($payment !== '')
        {
            try
            {
                $this
                    ->get_database_aggregate()
                    ->add_order_note($order->info['order_id'], 0, self::approval_line($payment))
                ;
            }
            catch (\Throwable $e)
            {
                $this->log_exception($e, $order->info['order_id']);
            }
        }

        $this->send_update_email($order);

        // The result is recorded: the cart is not needed any more
        try
        {
            $this->clear_cart($order);
        }
        catch (\Throwable $e)
        {
            $this->log_exception($e, $order->info['order_id']);
        }
    }

    /**
     * Sends the e-mail about the order change; a failure is logged, the recorded result stays
     *
     * @param       OsCommerceOrder     $order      Order
     */
    protected function send_update_email(OsCommerceOrder $order)
    {
        try
        {
            $this
                ->get_mailer_aggregate()
                ->send_order_update_email($order)
            ;
        }
        catch (\Throwable $e)
        {
            $this->log_exception($e, $order->info['order_id']);
        }
    }

    /**
     * The request could not be processed. A temporary failure of a signed request: the gateway
     * sends its notification again, the customer waits for the result. Otherwise the
     * notification is not accepted and the customer is told that the result is not known.
     *
     * @param       integer     $order_id           Order id
     * @param       array       $callback_data      Gateway fields of the request
     * @param       boolean     $temporary          The result may still come
     */
    protected function not_processed($order_id, array $callback_data, $temporary)
    {
        $this->unlock_order();

        if ($this->_is_server_callback)
        {
            if ($temporary)
            {
                $this->callback_answer(503, 'RETRY');
            }

            $this->error_redirect();
        }

        if ($temporary)
        {
            $this->wait_page($order_id, $callback_data);
        }

        $this->unknown_page($order_id, $this->_is_signed);
    }

    /**
     * The page of a payment that is not finished: it opens itself again a few times and
     * then says that the result is not known yet
     *
     * @param       integer     $order_id           Order id
     * @param       array       $callback_data      Signed fields of the return
     * @param       boolean     $checked            False within the window of the order: the order
     *                                              was not checked, the last page adds no note
     */
    protected function wait_page($order_id, array $callback_data, $checked = true)
    {
        $this->unlock_order();

        $shown = isset($_GET['pne_wait']) && is_scalar($_GET['pne_wait']) ? max(0, (int) $_GET['pne_wait']) : 0;

        if ($shown >= self::MAX_WAIT_PAGES)
        {
            if (!$checked)
            {
                $this->message_page(MODULE_PAYMENT_PAYNETEASYFORM_UNKNOWN);
            }
            $this->unknown_page($order_id, true);
        }

        // The same signed fields: the order may get its result from the gateway notification.
        // Only the gateway and the customer of the order get here: the address carries the
        // return token of the order
        $fields = $callback_data;
        $fields['order_id'] = (int) $order_id;
        $token = $this->get_payment_aggregate()->return_token($order_id);
        if ($token !== '')
        {
            $fields['rt'] = $token;
        }
        $fields['pne_wait'] = $shown + 1;

        $this->message_page(MODULE_PAYMENT_PAYNETEASYFORM_PROCESSING,
                            $_SERVER['SCRIPT_NAME'] . '?' . http_build_query($fields, '', '&'));
    }

    /**
     * The page of a payment with a result that is not known: the order is not changed,
     * the merchant gets a note when the request was signed by the gateway
     *
     * @param       integer     $order_id           Order id
     * @param       boolean     $signed             The request has the signature of the gateway
     */
    protected function unknown_page($order_id, $signed)
    {
        $this->unlock_order();

        // Nobody waits for the result of another order
        if (!$signed && !$this->_is_owner)
        {
            tep_redirect(tep_href_link(FILENAME_DEFAULT));
        }

        if ($signed)
        {
            try
            {
                // Under the lock of the order: the gateway notification may give the result right now
                if ($this->lock_order($order_id))
                {
                    $status = $this->get_order_status_id($order_id);
                    if ($this->is_awaiting_payment($status))
                    {
                        $this->get_database_aggregate()->add_order_note($order_id, $status, self::UNKNOWN_RESULT_NOTE);
                    }
                    $this->unlock_order();

                    // The gateway notification has paid the order meanwhile: the cart of the
                    // returning customer is cleared, as for a return after the payment
                    if ($status === (int) MODULE_PAYMENT_PAYNETEASYFORM_SUCCESS_PAYMENT_ORDER_STATUS && !$this->_is_server_callback)
                    {
                        $this->clear_checkout_cart($order_id);
                        $this->success_redirect();
                    }
                }
            }
            catch (\Throwable $e)
            {
                $this->log_exception($e, $order_id);
            }
        }

        $this->message_page(MODULE_PAYMENT_PAYNETEASYFORM_UNKNOWN);
    }

    /**
     * A simple page with one of the fixed texts and a link to the shop
     *
     * @param       string          $text           Text for the customer
     * @param       string|null     $refresh_url    The page opens this address after WAIT_SECONDS
     */
    protected function message_page($text, $refresh_url = null)
    {
        $html = function ($value)
        {
            return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        };

        header('Content-Type: text/html; charset=UTF-8');
        // The address carries the signed fields: it is not kept or passed on
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');

        echo '<!DOCTYPE html><html><head><meta charset="UTF-8">'
           . ($refresh_url !== null ? '<meta http-equiv="refresh" content="' . self::WAIT_SECONDS . ';url=' . $html($refresh_url) . '">' : '')
           . '<title>' . $html(MODULE_PAYMENT_PAYNETEASYFORM_PROCESSING_TITLE) . '</title></head><body>'
           . '<h1>' . $html(MODULE_PAYMENT_PAYNETEASYFORM_PROCESSING_TITLE) . '</h1>'
           . '<p>' . $html($text) . '</p>'
           . '<p><a href="' . $html(tep_href_link(FILENAME_DEFAULT)) . '">' . $html(STORE_NAME) . '</a></p>'
           . '</body></html>';
        exit;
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
            if ($error_code === 'declined')
            {
                $this->callback_answer(200, 'OK');
            }
            $this->callback_answer(400, 'ERROR');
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
            $this->callback_answer(200, 'OK');
        }

        tep_redirect(tep_href_link(FILENAME_CHECKOUT_SUCCESS, '', 'SSL'));
    }

    /**
     * Answers the gateway notification with the code and a short text
     *
     * @param       integer     $code           HTTP code: 200 processed, 503 send again, 400 not accepted
     * @param       string      $text           Text of the answer
     * @param       integer     $retry_after    Seconds after which a 503 answer asks to send again
     */
    protected function callback_answer($code, $text, $retry_after = 60)
    {
        $this->unlock_order();

        http_response_code((int) $code);
        if ((int) $code === 503)
        {
            header('Retry-After: ' . (int) $retry_after);
        }
        else
        {
            header_remove('Retry-After');
        }

        echo $text;
        exit;
    }

    /**
     * The answer to a request that is neither signed by the gateway for the order nor from the
     * customer of the order: the same for any order number, given without reading the order.
     * A notification gets 400, a browser goes to the home page of the shop.
     */
    protected function outsider_answer()
    {
        if ($this->_is_server_callback)
        {
            $this->callback_answer(400, 'ERROR');
        }

        tep_redirect(tep_href_link(FILENAME_DEFAULT));
    }

    /**
     * A customer request within the window of the order: the order is shown as it is, without
     * its lock or a gateway request. A paid order goes to the success page, any other waits.
     *
     * @param       integer     $order_id           Order id
     * @param       array       $callback_data      Gateway fields of the request
     */
    protected function window_page($order_id, array $callback_data)
    {
        if ($this->get_order_status_id($order_id) === (int) MODULE_PAYMENT_PAYNETEASYFORM_SUCCESS_PAYMENT_ORDER_STATUS)
        {
            $this->clear_checkout_cart($order_id);
            $this->success_redirect();
        }

        $this->wait_page($order_id, $callback_data, false);
    }

    /**
     * The control code of the gateway fields, empty if none
     *
     * @param       array       $callback_data      Gateway fields of the request
     *
     * @return      string
     */
    protected static function control_of(array $callback_data)
    {
        foreach (array('control', 'merchant_control') as $field)
        {
            if (isset($callback_data[$field]) && (string) $callback_data[$field] !== '')
            {
                return (string) $callback_data[$field];
            }
        }

        return '';
    }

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

    /**
     * Method clears shopping cart of the order customer
     *
     * The gateway returns the customer with a cross-site POST,
     * which may come without the shop session: the saved cart is cleared too.
     *
     * @param       OsCommerceOrder     $order      Order
     */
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

        // The checkout of the order is finished in this session
        unset($_SESSION['payneteasyform_cart']);
    }

    /**
     * Clears the cart of the returning customer once, after the order was paid by the gateway
     * notification: only the cart this session checked out for the order, unchanged since then.
     * A later visit, or a cart changed after the checkout, is not touched.
     *
     * @param       integer     $order_id       Order id
     */
    protected function clear_checkout_cart($order_id)
    {
        if (   !isset($_SESSION['payneteasyform_cart']['order_id'], $_SESSION['payneteasyform_cart']['cart_id'])
            || (int) $_SESSION['payneteasyform_cart']['order_id'] !== (int) $order_id)
        {
            return;
        }

        $cart_id = (string) $_SESSION['payneteasyform_cart']['cart_id'];

        // The cart was changed after the checkout: it is not cleared and not checked again
        if ($cart_id === '' || !isset($GLOBALS['cart']->cartID) || (string) $GLOBALS['cart']->cartID !== $cart_id)
        {
            unset($_SESSION['payneteasyform_cart']);
            return;
        }

        // The mark is dropped by clear_cart() after the cart was cleared: a failure is
        // retried on the next visit
        try
        {
            if ($this->is_order_of_session_customer($order_id))
            {
                $this->clear_cart($this->get_order($order_id));
            }
            else
            {
                unset($_SESSION['payneteasyform_cart']);
            }
        }
        catch (\Throwable $e)
        {
            $this->log_exception($e, $order_id);
        }
    }

    /**
     * Log exception message
     *
     * @param       \Throwable      $error      Exception to log
     * @param       integer         $order_id   Order the request is for, 0 if not known
     */
    protected function log_exception(\Throwable $error, $order_id = 0)
    {
        // The catalog has no logger class: write to the PHP error log.
        // The message is shortened and customer values are hidden
        try
        {
            $this->get_payment_aggregate();
            $text = PaynetPaymentAggregate::describe_exception($error);
        }
        catch (\Throwable $e)
        {
            $text = get_class($error) . ' (code ' . (int) $error->getCode() . ')';
        }

        error_log('PaynetEasy: ' . $text . ($order_id ? ', order ' . (int) $order_id : ''));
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
$order_id      = isset($_GET['order_id']) && is_scalar($_GET['order_id']) ? (int) $_GET['order_id'] : 0;

try
{
    $sale_finisher->finish_sale($order_id, $gateway_fields, $is_server_callback, $return_token);
}
catch (\Throwable $e)
{
    $sale_finisher->fail($e, $order_id);
}