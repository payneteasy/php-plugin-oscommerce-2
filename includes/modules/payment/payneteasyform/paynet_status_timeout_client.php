<?php

namespace PaynetEasy\PaynetEasyApi;

use PaynetEasy\PaynetEasyApi\Transport\GatewayClient;
use PaynetEasy\PaynetEasyApi\Transport\Request;

/**
 * Gateway client with short timeouts for the status request.
 *
 * The status request runs under the order lock, and a second request waits for that lock only
 * 15 seconds. With the library timeouts (10 + 60 seconds) a slow gateway keeps the lock long
 * enough for a parallel notification to get 503. A status answer slower than 10 seconds is a
 * temporary failure here: the status request only reads, and the notification or the customer
 * return repeats it.
 *
 * Other requests (sale-form) keep the library timeouts: a shorter timeout there would lose
 * the answer to a payment that may have been created.
 */
class PaynetStatusTimeoutClient extends GatewayClient
{
    /**
     * Connection timeout of the status request, seconds
     */
    const STATUS_CONNECT_TIMEOUT = 5;

    /**
     * Total timeout of the status request, seconds
     */
    const STATUS_TIMEOUT = 10;

    /**
     * {@inheritdoc}
     */
    protected function sendRequest(Request $request)
    {
        if ($request->getApiMethod() !== 'status')
        {
            return parent::sendRequest($request);
        }

        $options = $this->curlOptions;

        $this->curlOptions[CURLOPT_CONNECTTIMEOUT] = self::STATUS_CONNECT_TIMEOUT;
        $this->curlOptions[CURLOPT_TIMEOUT]        = self::STATUS_TIMEOUT;

        try
        {
            return parent::sendRequest($request);
        }
        finally
        {
            $this->curlOptions = $options;
        }
    }
}
