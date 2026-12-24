<?php

use PaynetEasy\PaynetEasyApi\PaynetDatabaseAggregate;
use PaynetEasy\PaynetEasyApi\PaynetPaymentAggregate;

use order as OsCommerceOrder;

/**
 * Payment plugin for PaynetEasy
 */
class payneteasyform
{
    /**
     * Payment method system code
     *
     * @var string
     */
    public $code;

    /**
     * Payment method module name (for admin interface)
     *
     * @var string
     */
    public $title;

    /**
     * Payment merhod description
     *
     * @var string
     */
    public $description;

    /**
     * Payment method name (for checkout form)
     *
     * @var string
     */
    public $public_title;

    /**
     * Payment method sort order
     *
     * @var string
     */
    public $sort_order;

    /**
     * Is payment method enabled
     *
     * @var bool
     */
    public $enabled;

    /**
     * PaynetEasy library config
     *
     * @var array
     */
    protected $_config = array();

    /**
     * Aggregate for different database operations for order
     * For lazy load use payneteasyform::get_database_aggregate()
     *
     * @see payneteasyform::get_database_aggregate()
     *
     * @var \PaynetEasy\PaynetEasyApi\PaynetDatabaseAggregate
     */
    protected $_database_aggregate;

    /**
     * Aggregate for payment by Paynet
     * For lazy load use payneteasyform::get_payment_aggregate()
     *
     * @see payneteasyform::get_payment_aggregate()
     *
     * @var \PaynetEasy\PaynetEasyApi\PaynetPaymentAggregate
     */
    protected $_payment_aggregate;

    /**
     * Logger instance
     *
     * @var \logger
     */
    protected $_logger;

    /**
     * Set object public config fields.
     */
    public function __construct()
    {
        $this->code         = 'payneteasyform';
        $this->title        = MODULE_PAYMENT_PAYNETEASYFORM_TITLE;
        $this->public_title = MODULE_PAYMENT_PAYNETEASYFORM_PUBLIC_TITLE;
        $this->description  = MODULE_PAYMENT_PAYNETEASYFORM_DESCRIPTION;
        // The settings do not exist until the module is installed
        $this->sort_order   = defined('MODULE_PAYMENT_PAYNETEASYFORM_SORT_ORDER')
                            ? MODULE_PAYMENT_PAYNETEASYFORM_SORT_ORDER
                            : 0;
        $this->enabled      = defined('MODULE_PAYMENT_PAYNETEASYFORM_STATUS')
                            && MODULE_PAYMENT_PAYNETEASYFORM_STATUS == 'Yes';

        // Without valid order statuses a paid order could not be told from an unpaid one:
        // the module is not offered at checkout until they are set
        if (defined('MODULE_PAYMENT_PAYNETEASYFORM_STATUS') && !self::statuses_valid())
        {
            $this->enabled     = false;
            if (defined('MODULE_PAYMENT_PAYNETEASYFORM_STATUSES_INVALID'))
            {
                $this->description = '<strong style="color:red">' . MODULE_PAYMENT_PAYNETEASYFORM_STATUSES_INVALID . '</strong><br>' . $this->description;
            }
        }
    }

    /**
     * True, if the statuses after a payment are set, differ from each other
     * and from the status of a new order
     *
     * @return      boolean
     */
    public static function statuses_valid()
    {
        if (!defined('MODULE_PAYMENT_PAYNETEASYFORM_SUCCESS_PAYMENT_ORDER_STATUS')
            || !defined('MODULE_PAYMENT_PAYNETEASYFORM_ERROR_PAYMENT_ORDER_STATUS'))
        {
            return false;
        }

        $success = (int) MODULE_PAYMENT_PAYNETEASYFORM_SUCCESS_PAYMENT_ORDER_STATUS;
        $error   = (int) MODULE_PAYMENT_PAYNETEASYFORM_ERROR_PAYMENT_ORDER_STATUS;
        $new     = (int) DEFAULT_ORDERS_STATUS_ID;

        return $success > 0 && $error > 0 && $success !== $error && $success !== $new && $error !== $new;
    }

    /**
     * Return payment method id and title for checkout form
     *
     * @return array
     */
    public function selection()
    {
        return array
        (
            'id'        => $this->code,
            'module'    => $this->public_title
        );
    }

    /**
     * Return javascript code for front end order validation
     *
     * @return string
     */
    public function javascript_validation()
    {
    }

    /**
     * Check order data after payment method has been selected
     */
    public function pre_confirmation_check()
    {
    }

    /**
     * Check or process order data before proceeding to payment confirmation
     */
    public function confirmation()
    {
    }

    /**
     * Return the html form hidden elements sent as POST data to the payment gateway
     */
    public function process_button()
    {
    }

    /**
     * Check order data before order finalising
     */
    public function before_process()
    {
    }

    /**
     * Method starts order processing in Paynet
     * and redirect customer to PaynetEasy gateway.
     *
     * :KLUDGE:         Imenem          09.07.13
     *
     * Method breaks original OsCommerce order processing flow:
     * - Get order from $GLOBALS
     * - Save order data to database
     * - Start order processing in PaynetEasy
     * - Redirect customer to PaynetEasy payment form
     * After PaynetEasy payment form submit customer returns
     * to ext/modules/payment/payneteasyform/sale_finisher.php
     */
    public function after_process()
    {
        $order      = $this->get_order();

        if (!empty($GLOBALS['insert_id']))
        {
            // checkout_process.php has already saved the order
            $order->info['order_id'] = (int) $GLOBALS['insert_id'];
        }
        else
        {
            $this
                ->get_database_aggregate()
                ->save_all_order_data($order)
            ;
        }

        try
        {
            // A wrong setting is a technical problem of the shop, not of the customer data
            $setting = $this->get_invalid_setting();
            if ($setting !== null)
            {
                error_log('PaynetEasy: the module setting "' . $setting . '" is empty or not valid, the payment was not started');
                throw new RuntimeException('The module settings do not allow to start the payment');
            }

            $response = $this
                ->get_payment_aggregate()
                ->start_sale($order, $this->get_return_url($order));
            ;

            // The return is accepted only for the payment started here
            if (strlen((string) $response->getPaymentPaynetId()) === 0)
            {
                throw new RuntimeException('The gateway did not return the payment id');
            }

            $this
                ->get_database_aggregate()
                ->insert_payment($order->info['order_id'],
                                 $response->getPaymentPaynetId(),
                                 $this->get_payment_aggregate()->get_order_amount($order),
                                 $order->info['currency'])
            ;

            $this->remember_checkout_cart($order->info['order_id']);
        }
        catch (\Throwable $e)
        {
            $this->log_exception($e);
            try
            {
                $this->cancel_order($order);
            }
            catch (\Throwable $cancel_error)
            {
                $this->log_exception($cancel_error);
            }
            // The customer data did not pass the checks of the gateway (phone, address):
            // the customer is asked to correct them
            $this->error_redirect($e instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException
                                  && empty($response) ? 'data' : 'technical');
        }

        tep_redirect($response->getRedirectUrl());
    }

    /**
     * Name of the first module setting that does not allow to start a payment, null if all
     * are set: login, end point, signing key, https URL of the gateway of the active mode
     *
     * @return      string|null
     */
    protected function get_invalid_setting()
    {
        $value = function ($name)
        {
            return defined($name) ? trim((string) constant($name)) : '';
        };

        foreach (array('MODULE_PAYMENT_PAYNETEASYFORM_LOGIN', 'MODULE_PAYMENT_PAYNETEASYFORM_SIGNING_KEY') as $name)
        {
            if ($value($name) === '')
            {
                return $name;
            }
        }

        if (!preg_match('/^\d+$/', $value('MODULE_PAYMENT_PAYNETEASYFORM_END_POINT')) || (int) $value('MODULE_PAYMENT_PAYNETEASYFORM_END_POINT') <= 0)
        {
            return 'MODULE_PAYMENT_PAYNETEASYFORM_END_POINT';
        }

        $modes = array
        (
            'sandbox'       => 'MODULE_PAYMENT_PAYNETEASYFORM_SANDBOX_GATEWAY',
            'production'    => 'MODULE_PAYMENT_PAYNETEASYFORM_PRODUCTION_GATEWAY'
        );
        // The mode and the address exactly as the library gets them
        $mode = defined('MODULE_PAYMENT_PAYNETEASYFORM_GATEWAY_MODE') ? (string) MODULE_PAYMENT_PAYNETEASYFORM_GATEWAY_MODE : '';
        if (!isset($modes[$mode]))
        {
            return 'MODULE_PAYMENT_PAYNETEASYFORM_GATEWAY_MODE';
        }

        // The rule of the library for the gateway address
        $this->get_payment_aggregate();
        if (   !defined($modes[$mode])
            || !\PaynetEasy\PaynetEasyApi\Util\Validator::validateByRule(constant($modes[$mode]),
                                                                       \PaynetEasy\PaynetEasyApi\Util\Validator::HTTPS_URL, false))
        {
            return $modes[$mode];
        }

        return null;
    }

    /**
     * Remembers in the session the cart checked out for the order: the cart is cleared once,
     * when the customer comes back after the payment, and only if it was not changed
     *
     * @param       integer     $order_id       Order id
     */
    protected function remember_checkout_cart($order_id)
    {
        if (isset($_SESSION))
        {
            $_SESSION['payneteasyform_cart'] = array
            (
                'order_id'  => (int) $order_id,
                'cart_id'   => isset($GLOBALS['cart']->cartID) ? (string) $GLOBALS['cart']->cartID : ''
            );
        }
    }

    /**
     * Return array with error message
     * Error message array format:
     * ['title' => string, 'error' => string]
     *
     * @return      array
     */
    public function get_error()
    {
        // The request carries only an error code, the text comes from the language file
        $code = isset($_REQUEST['error']) ? (string) $_REQUEST['error'] : '';

        $texts = array
        (
            'declined'  => MODULE_PAYMENT_PAYNETEASYFORM_DECLINED,
            'data'      => MODULE_PAYMENT_PAYNETEASYFORM_DATA_ERROR
        );

        return array
        (
            'title' => MODULE_PAYMENT_PAYNETEASYFORM_NOT_PASSED,
            'error' => isset($texts[$code]) ? $texts[$code] : MODULE_PAYMENT_PAYNETEASYFORM_TECHNICAL_ERROR
        );
    }

    /**
     * Return true, if module already installed
     *
     * @return  bool
     */
    public function check()
    {
        $is_module_installed = tep_db_query("SELECT `configuration_value` from " . TABLE_CONFIGURATION .
                                            " WHERE `configuration_key` = 'MODULE_PAYMENT_PAYNETEASYFORM_STATUS'");
        return (bool) tep_db_num_rows($is_module_installed);
    }

    /**
     * Install module config fields to DB
     */
    public function install()
    {
        $this->add_config_field('MODULE_PAYMENT_PAYNETEASYFORM_STATUS',
                                'Module enabled?',
                                'Enable PaynetEasy payment form?',
                                'No',
                                "tep_cfg_select_option(array('Yes', 'No'), ");

        $this->add_config_field('MODULE_PAYMENT_PAYNETEASYFORM_SORT_ORDER',
                                'Sort order',
                                'Sort order of display. Lowest is displayed first.');

        $this->add_config_field('MODULE_PAYMENT_PAYNETEASYFORM_END_POINT',
                                'End point',
                                'End point for PaynetEasy gateway');

        $this->add_config_field('MODULE_PAYMENT_PAYNETEASYFORM_LOGIN',
                                'Merchant login',
                                'Merchant login for PaynetEasy');

        $this->add_config_field('MODULE_PAYMENT_PAYNETEASYFORM_SIGNING_KEY',
                                'Merchant signing key',
                                'Merchant key for gateway queries sign');

        $this->add_config_field('MODULE_PAYMENT_PAYNETEASYFORM_SANDBOX_GATEWAY',
                                'Sandbox gateway URL');

        $this->add_config_field('MODULE_PAYMENT_PAYNETEASYFORM_PRODUCTION_GATEWAY',
                                'Production gateway URL');

        $this->add_config_field('MODULE_PAYMENT_PAYNETEASYFORM_GATEWAY_MODE',
                                'Gateway mode',
                                'Select production mode for real order processing',
                                'sandbox',
                                "tep_cfg_select_option(array('sandbox', 'production'), ");

        // Defaults: "Processing" of the shop for a paid order, an own status for a failed payment
        $this->add_config_field('MODULE_PAYMENT_PAYNETEASYFORM_SUCCESS_PAYMENT_ORDER_STATUS',
                                'Order status after success payment',
                                'Must differ from the status of a new order.',
                                (string) $this->find_or_create_status('Processing', false),
                                "tep_cfg_pull_down_order_statuses(",
                                "tep_get_order_status_name");

        $this->add_config_field('MODULE_PAYMENT_PAYNETEASYFORM_ERROR_PAYMENT_ORDER_STATUS',
                                'Order status after payment with error',
                                'Must differ from the status of a new order and of a paid order.',
                                (string) $this->find_or_create_status('Payment failed', true),
                                "tep_cfg_pull_down_order_statuses(",
                                "tep_get_order_status_name");
    }

    /**
     * Id of the order status with the name, created for every language when it is
     * missing and $create is true; 0 when it is missing and not created
     *
     * @param       string      $name       Status name
     * @param       boolean     $create     Create a missing status
     *
     * @return      integer
     */
    protected function find_or_create_status($name, $create)
    {
        $row = tep_db_fetch_array(tep_db_query(
            "select orders_status_id from " . TABLE_ORDERS_STATUS . " where orders_status_name = '" . tep_db_input($name) . "' limit 1"
        ));
        if ($row)
        {
            return (int) $row['orders_status_id'];
        }
        if (!$create)
        {
            return 0;
        }

        $max = tep_db_fetch_array(tep_db_query("select max(orders_status_id) as max_id from " . TABLE_ORDERS_STATUS));
        $id  = (int) $max['max_id'] + 1;

        $languages = tep_db_query("select languages_id from " . TABLE_LANGUAGES);
        while ($language = tep_db_fetch_array($languages))
        {
            tep_db_perform(TABLE_ORDERS_STATUS, array
            (
                'orders_status_id'   => $id,
                'language_id'        => (int) $language['languages_id'],
                'orders_status_name' => $name
            ));
        }

        return $id;
    }

    /**
     * Remove module config fields from DB
     */
    public function remove()
    {
        tep_db_query("DELETE FROM " . TABLE_CONFIGURATION .
                     " WHERE `configuration_key` in ('" . implode("', '", $this->keys()) . "')");
    }

    /**
     * Get module config fields list
     *
     * @return array
     */
    public function keys()
    {
        return array
        (
            'MODULE_PAYMENT_PAYNETEASYFORM_STATUS',
            'MODULE_PAYMENT_PAYNETEASYFORM_SORT_ORDER',
            'MODULE_PAYMENT_PAYNETEASYFORM_END_POINT',
            'MODULE_PAYMENT_PAYNETEASYFORM_LOGIN',
            'MODULE_PAYMENT_PAYNETEASYFORM_SIGNING_KEY',
            'MODULE_PAYMENT_PAYNETEASYFORM_SANDBOX_GATEWAY',
            'MODULE_PAYMENT_PAYNETEASYFORM_PRODUCTION_GATEWAY',
            'MODULE_PAYMENT_PAYNETEASYFORM_GATEWAY_MODE',
            'MODULE_PAYMENT_PAYNETEASYFORM_SUCCESS_PAYMENT_ORDER_STATUS',
            'MODULE_PAYMENT_PAYNETEASYFORM_ERROR_PAYMENT_ORDER_STATUS'
        );
    }

    /**
     * Add module config field to DB
     *
     * @staticvar       int         $sort_order         Field sort order, increments on each method call
     *
     * @param           string      $key                Config field key
     * @param           string      $title              Config field title
     * @param           string      $description        Config field description
     * @param           string      $default_value      Config field default value
     * @param           string      $set_function           Function for config field display
     */
    protected function add_config_field($key, $title, $description = '', $value = '', $set_function = '', $use_function = '')
    {
        static $sort_order = 1;

        tep_db_perform(TABLE_CONFIGURATION, array
        (
            'configuration_title'       => $title,
            'configuration_key'         => $key,
            'configuration_value'       => $value,
            'configuration_description' => $description,
            'configuration_group_id'    => 6,
            'sort_order'                => $sort_order,
            'set_function'              => $set_function,
            'use_function'              => $use_function,
            'date_added'                => 'now()'
        ));

        ++$sort_order;
    }

    /**
     * Get order
     *
     * @return      order
     */
    protected function get_order()
    {
        $order                          = $GLOBALS['order'];
        $order->totals                  = $GLOBALS['order_totals'];
        $order->customer['customer_id'] = $GLOBALS['customer_id'];
        $order->info['language_id']     = $GLOBALS['languages_id'];

        return $order;
    }

    /**
     * Get URL for final order processing
     *
     * @param       OsCommerceOrder         $order      Order
     *
     * @return      string
     */
    protected function get_return_url(OsCommerceOrder $order)
    {
        // The return token tells the customer of the order from anyone else who knows its number
        // (the gateway notification address is built from this one and carries it too, it is
        // not used there)
        $order_id = (int) $order->info['order_id'];

        return tep_href_link('ext/modules/payment/payneteasyform/sale_finisher.php',
                             'order_id=' . $order_id . '&rt=' . $this->get_payment_aggregate()->return_token($order_id),
                             'SSL');
    }

    /**
     * Log exception message
     *
     * @param       \Throwable      $error      Exception to log
     */
    protected function log_exception(\Throwable $error)
    {
        // The catalog has no logger class: write to the PHP error log.
        // The message is shortened and customer values are hidden, the stack is not logged
        try
        {
            $this->get_payment_aggregate();
            $text = PaynetPaymentAggregate::describe_exception($error);
        }
        catch (\Throwable $e)
        {
            $text = get_class($error) . ' (code ' . (int) $error->getCode() . ')';
        }

        error_log('PaynetEasy: ' . $text);
    }

    /**
     * Cancel order
     *
     * @param       OsCommerceOrder         $order              Order
     */
    protected function cancel_order(OsCommerceOrder $order)
    {
        $order->info['order_status']    = MODULE_PAYMENT_PAYNETEASYFORM_ERROR_PAYMENT_ORDER_STATUS;
        $order->info['comments']        = MODULE_PAYMENT_PAYNETEASYFORM_TECHNICAL_ERROR;

        // No e-mail is sent here: the history does not say the customer was notified
        $this
            ->get_database_aggregate()
            ->update_order_status($order, false)
        ;
    }

    /**
     * Redirect customer to payment result page with error message
     *
     * @param       string      $error_code         Error code: 'technical' or 'declined'
     */
    protected function error_redirect($error_code = 'technical')
    {
        $params  = 'payment_error=' . $this->code . '&error=' . urlencode($error_code);
        tep_redirect(tep_href_link(FILENAME_CHECKOUT_PAYMENT, $params, 'SSL'));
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
            require_once __DIR__ . '/payneteasyform/paynet_database_aggregate.php';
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
            require_once __DIR__ . '/payneteasyform/paynet_payment_aggregate.php';
            $this->_payment_aggregate = new PaynetPaymentAggregate;
        }

        return $this->_payment_aggregate;
    }
}