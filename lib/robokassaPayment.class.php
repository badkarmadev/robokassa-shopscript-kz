<?php

/**
 * @property-read string  $merchant_login
 * @property-read string  $merchant_pass1
 * @property-read string  $merchant_pass2
 * @property-read string  $merchant_test_pass1
 * @property-read string  $merchant_test_pass2
 * @property-read string  $hash
 * @property-read string  $locale
 * @property-read string  $testmode
 * @property-read string  $telegram_debug
 * @property-read string  $telegram_bot_token
 * @property-read string  $telegram_chat_id
 * @property-read string  $gateway_currency
 * @property-read string  $merchant_currency
 * @property-read int     $lifetime
 * @property-read boolean $commission
 * @property-read boolean $receipt
 * @property-read boolean $skip_zero_item
 * @property-read string  $sno
 * @property-read string  $payment_object_type_product
 * @property-read string  $payment_object_type_service
 * @property-read string  $payment_object_type_shipping
 * @property-read string  $payment_method_type
 *
 * @link https://docs.robokassa.ru/ru/
 * @link https://docs.robokassa.ru/#6865
 *
 */
class robokassaPayment extends waPayment implements waIPayment
{
    private static $url = 'https://auth.robokassa.kz/Merchant/';
    private static $telegram_debug_enabled = null;
    private static $telegram_bot_token = null;
    private static $telegram_chat_id = null;

    private $order_id;
    private $request_testmode = 1;

    public function allowedCurrency()
    {
        $currency = $this->merchant_currency ? $this->merchant_currency : 'RUB';
        $currency = preg_split('@\W@', $currency);
        return array_intersect($currency, array('RUB', 'KZT', 'USD', 'EUR'));
    }

    public function payment($payment_form_data, $order_data, $auto_submit = false)
    {
        $this->initDebugConfig();
        $order = waOrder::factory($order_data);
        $allowed_currency = $this->allowedCurrency();
        if (!in_array($order->currency, $allowed_currency)) {
            throw new waException(sprintf('Unsupported currency %s', $order->currency));
        }
        $description = preg_replace('/[^\.\?,\[]\(\):;"@\\%\s\w\d]+/', ' ', $order->description);
        $description = preg_replace('/[\s]{2,}/', ' ', $description);

        $sum = $order->total;
        if ($this->commission) {
            $sum = $this->getCommission($sum);
        }

        $form_fields = array(
            'MerchantLogin'  => $this->merchant_login,
            'OutSum'         => number_format($sum, 2, '.', ''),
            'InvId'          => $order->id,
            'Receipt'        => $this->getReceiptData($order),
        );

        if ($form_fields['Receipt'] === null) {
            unset($form_fields['Receipt']);
        } else {
            $form_fields['Receipt'] = urlencode($form_fields['Receipt']);
        }

        $signature_fields = $form_fields;
        $form_fields['SignatureValue'] = $this->getPaymentHash($signature_fields);
        if ($this->receipt) {
            if ($email = $order->getContactField('email')) {
                $form_fields['Email'] = $email;
            }
        }
        if ($this->testmode) {
            $form_fields['IsTest'] = '1';
        }
        $form_fields['Description'] = mb_substr($description, 0, 100, "UTF-8");
        if ($this->gateway_currency) {
            $form_fields['IncCurrLabel'] = $this->gateway_currency;
        }
        $form_fields['Culture'] = $this->locale;
        $form_fields['Encoding'] = 'utf-8';
        if (!empty($this->lifetime)) {
            $form_fields['ExpirationDate'] = date('c', strtotime(sprintf('+%d hour', max(1, $this->lifetime))));
        }

        $this->debugLog('payment_init', array(
            'order_id' => $order->id,
            'hash' => $this->hash,
            'testmode' => (int)$this->testmode,
            'signature_base_masked' => $this->getPaymentHashBase($signature_fields, true),
            'signature' => $form_fields['SignatureValue'],
            'signature_variants' => $this->getPaymentSignatureVariants($signature_fields),
            'form_fields' => $this->sanitizeForLog($form_fields),
        ));

        $view = wa()->getView();
        $form_url = self::$url.'Index.aspx';

        $view->assign(compact('form_fields', 'form_url', 'auto_submit'));

        return $view->fetch($this->path.'/templates/payment.html');
    }

    private function getPaymentHash($form_fields)
    {
        $hash_string = $this->getPaymentHashBase($form_fields);
        switch ($this->hash) {
            case 'sha256':
                if (function_exists('hash') && function_exists('hash_algos') && in_array('sha256', hash_algos())) {
                    $hash = hash($this->hash, $hash_string);
                } else {
                    throw new waException('sha256 not supported');
                }
                break;
            case 'sha1':
                $hash = sha1($hash_string);
                break;
            case 'md5':
            default:
                $hash = md5($hash_string);
                break;
        }
        return $hash;
    }

    private function getPaymentHashBase($form_fields, $mask_password = false)
    {
        $password = $this->testmode ? $this->merchant_test_pass1 : $this->merchant_pass1;
        if ($mask_password) {
            $password = $this->testmode ? '[merchant_test_pass1]' : '[merchant_pass1]';
        }

        $hash_fields = array(
            ifset($form_fields['MerchantLogin'], ''),
            ifset($form_fields['OutSum'], ''),
            ifset($form_fields['InvId'], ''),
        );
        if (isset($form_fields['Receipt'])) {
            $hash_fields[] = $form_fields['Receipt'];
        }

        $hash_string = implode(':', $hash_fields).':'.$password;
        return $hash_string;
    }

    private function getPaymentHashBaseWithoutShp($form_fields, $mask_password = false)
    {
        $password = $this->testmode ? $this->merchant_test_pass1 : $this->merchant_pass1;
        if ($mask_password) {
            $password = $this->testmode ? '[merchant_test_pass1]' : '[merchant_pass1]';
        }

        $hash_fields = array(
            ifset($form_fields['MerchantLogin'], ''),
            ifset($form_fields['OutSum'], ''),
            ifset($form_fields['InvId'], ''),
        );
        if (isset($form_fields['Receipt'])) {
            $hash_fields[] = $form_fields['Receipt'];
        }

        return implode(':', $hash_fields).':'.$password;
    }

    private function getPaymentSignatureVariants($form_fields)
    {
        $current_base = $this->getPaymentHashBase($form_fields);
        $base_without_shp = $this->getPaymentHashBaseWithoutShp($form_fields);

        return array(
            'md5_current' => md5($current_base),
            'sha1_current' => sha1($current_base),
            'sha256_current' => function_exists('hash') ? hash('sha256', $current_base) : null,
            'md5_without_shp' => md5($base_without_shp),
            'base_without_shp_masked' => $this->getPaymentHashBaseWithoutShp($form_fields, true),
        );
    }


    protected function callbackInit($request)
    {
        $this->initDebugConfig();
        if (!empty($request['InvId']) && intval($request['InvId'])) {
            $this->app_id = ifempty($request['Shp_wa_app_id'], ifempty($request['shp_wa_app_id'], ifset($request['app_id'])));
            $this->merchant_id = ifempty($request['Shp_wa_merchant_id'], ifempty($request['shp_wa_merchant_id'], ifset($request['merchant_id'])));
            $this->request_testmode = ifempty($request['Shp_wa_testmode'], ifempty($request['shp_wa_testmode']));
            $this->order_id = intval($request['InvId']);
        } elseif (!empty($request['app_id']) || !empty($request['shp_wa_app_id']) || !empty($request['Shp_wa_app_id'])) {
            $this->app_id = ifempty($request['Shp_wa_app_id'], ifempty($request['shp_wa_app_id'], ifset($request['app_id'])));
            $this->merchant_id = ifset($request['merchant_id'], ifempty($request['Shp_wa_merchant_id'], ifset($request['shp_wa_merchant_id'])));
        }
        return parent::callbackInit($request);
    }

    public function callbackHandler($request)
    {
        $this->initDebugConfig();
        $transaction_data = $this->formalizeData($request);
        $transaction_result = ifempty($request['transaction_result'], 'success');

        $this->debugLog('callback_'.$transaction_result, array(
            'order_id' => $this->order_id,
            'request' => $this->sanitizeForLog($request),
        ));

        $url = null;
        $app_payment_method = null;

        switch ($transaction_result) {
            case 'result':
                $this->verifySign($request);

                if ($this->commission) {
                    $amount = $this->getRates($transaction_data['amount']);
                    if ($amount && ($amount != $transaction_data['amount'])) {
                        $template = ' С магазина была удержана комиссия, фактическая полученная сумма %0.2f';
                        $transaction_data['view_data'] .= sprintf($template, $transaction_data['amount']);
                        $transaction_data['amount'] = $amount;
                    }
                }

                $app_payment_method = self::CALLBACK_PAYMENT;
                $transaction_data['state'] = self::STATE_CAPTURED;
                $transaction_data['type'] = self::OPERATION_AUTH_CAPTURE;
                break;
            case 'success':
                $url = $this->getAdapter()->getBackUrl(waAppPayment::URL_SUCCESS, $transaction_data);
                break;
            case 'failure':
                if ($this->order_id && $this->app_id) {
                    $operation_state = $this->getOperationState($this->order_id);
                    if ($operation_state) {
                        $this->debugLog('operation_state_failure', $operation_state);
                    }
                    $app_payment_method = self::CALLBACK_NOTIFY;
                    $transaction_data['type'] = self::OPERATION_CHECK;
                    $transaction_data['view_data'] = 'Неуспешная попытка оплаты заказа';
                    if (!empty($operation_state['state_description'])) {
                        $transaction_data['view_data'] .= '. '.$operation_state['state_description'];
                    }
                }
                $url = $this->getAdapter()->getBackUrl(waAppPayment::URL_FAIL, $transaction_data);
                break;
            default:
                $url = $this->getAdapter()->getBackUrl(waAppPayment::URL_FAIL, $transaction_data);
                break;
        }

        if ($app_payment_method) {
            $transaction_data = $this->saveTransaction($transaction_data, $request);
            $this->execAppCallback($app_payment_method, $transaction_data);
        }
        if ($transaction_result == 'result') {
            echo 'OK'.$this->order_id;
            return array(
                'template' => false,
            );
        } else {
            if ($url) {
                return array(
                    'redirect' => $url,
                );
            } else {
                return array(
                    'template' => $this->path.'/templates/callback.html',
                    'back_url' => $url,
                );
            }
        }
    }

    protected function formalizeData($transaction_raw_data)
    {
        $transaction_data = parent::formalizeData($transaction_raw_data);
        $transaction_data['view_data'] = '';
        if ($this->testmode || $this->request_testmode) {
            $transaction_data['view_data'] = 'Тестовый режим';
        }
        $transaction_data['native_id'] = $this->order_id;
        $transaction_data['order_id'] = $this->order_id;
        $transaction_data['amount'] = ifempty($transaction_raw_data['OutSum'], '');

        $currency = $this->allowedCurrency();
        if (in_array('RUB', $currency)) {
            $currency_id = 'RUB';
        } else {
            $currency_id = reset($currency);
        }

        $transaction_data['currency_id'] = $currency_id;
        return $transaction_data;
    }


    public static function settingGatewayCurrency($name, $params = array())
    {
        $default = array(
            'title_wrapper'       => false,
            'description_wrapper' => false,
            'control_wrapper'     => '%s%s%s',
        );
        $params = array_merge($params, $default);

        $data = array();


        if (!empty($params['instance']) && ($params['instance'] instanceof self)) {
            $params['instance']->initDebugConfig();
            $data['MerchantLogin'] = $params['instance']->merchant_login;
        }

        $params['options'] = self::getCurrencyOptions($data);

        if (empty($params['options'])) {
            $message = <<<HTML
<span class="errormsg">
    Произошла ошибка при получении списка доступных способов оплаты шлюза (Детали в логе платежного плагина).
</span>
HTML;
            if (!empty($params['value'])) {
                $template = <<<HTML
<span class="hint">
    Текущее значение настройки: <b>%s</b>.
</span>
HTML;
                $message .= sprintf($template, htmlentities($params['value'], ENT_QUOTES, waHtmlControl::$default_charset));
            } else {
                $message .= <<<HTML
<span class="hint">
    Покупателю будет предложено самостоятельно выбрать способ оплаты на сайте платежного шлюза.
</span>
HTML;
            }
            return waHtmlControl::getControl(waHtmlControl::HIDDEN, $name, $params).$message;
        } else {
            return waHtmlControl::getControl(waHtmlControl::SELECT, $name, $params);
        }
    }

    protected function initControls()
    {
        $this->registerControl('GatewayCurrency');
    }

    private function getCommission($amount)
    {
        if (!$this->gateway_currency) {
            throw new waPaymentException('Для расчета комиссии нужно выбрать способ оплаты.');
        }
        $params = array(
            'MerchantLogin' => $this->merchant_login,
            'IncCurrLabel'  => $this->gateway_currency,
            'IncSum'        => number_format(doubleval($amount), 2, '.', ''),
        );
        $xml = self::queryXmlService('CalcOutSumm', $params);
        if ($rate = (double)$xml->OutSum) {
            return $rate;
        }
        throw new waPaymentException(sprintf('Не удалось рассчитать комиссию для %s.', $this->gateway_currency));
    }

    private function getRates($amount)
    {
        if (!$this->gateway_currency) {
            throw new waPaymentException('Для расчета комиссии нужно выбрать способ оплаты.');
        }
        $params = array(
            'MerchantLogin' => $this->merchant_login,
            'IncCurrLabel'  => $this->gateway_currency,
            'OutSum'        => number_format(doubleval($amount), 2, '.', ''),
        );
        $xml = self::queryXmlService('GetRates', $params);

        $xpath = '/RatesList/Groups/Group/Items/Currency[@Label="%s"]/Rate';
        $xpath = sprintf($xpath, $this->gateway_currency);
        if ($namespaces = $xml->getNamespaces(true)) {
            $name = array();
            foreach ($namespaces as $id => $namespace) {
                $xml->registerXPathNamespace($name[] = 'wa'.$id, $namespace);
            }
            $xpath = preg_replace('@(^[/]*|[/]+)@', '$1'.implode(':', $name).':', $xpath);
        }

        if ($rates = $xml->xpath($xpath)) {
            $rate = reset($rates);
            return (double)$rate['IncSum'];
        }
        throw new waPaymentException(sprintf('Не удалось рассчитать комиссию для %s.', $this->gateway_currency));
    }

    private static function getCurrencyOptions($data = array())
    {
        $options = array();
        try {
            $params = array(
                'MerchantLogin' => $data['MerchantLogin'],
            );

            $xml = self::queryXmlService('GetCurrencies', $params);

            $options[] = array(
                'title' => 'На выбор покупателя на сайте шлюза',
                'value' => '',
                'group' => 'Пользовательский',
            );
            foreach ($xml->Groups as $xml_group) {
                foreach ($xml_group->Group as $xml_group_item) {
                    foreach ($xml_group_item->Items as $xml_items) {
                        foreach ($xml_items as $xml_item) {
                            $options[] = array(
                                'title' => (string)$xml_item['Name'].' — '.(string)$xml_item['Alias'],
                                'value' => (string)$xml_item['Label'],
                                'group' => (string)$xml_group_item['Description'],
                            );
                        }
                    }
                }
            }

        } catch (waException $ex) {
            self::log(preg_replace('/payment$/', '', strtolower(__CLASS__)), $ex->getMessage());
        }
        return $options;
    }

    /**
     * @param string   $service
     * @param string[] $params
     * @return SimpleXMLElement
     * @throws waException
     */
    private static function queryXmlService($service, $params = array())
    {
        $options = array(
            'format' => waNet::FORMAT_XML,
            'verify' => false,
        );

        if (!class_exists('waNet')) {
            throw new waPaymentException('Требуется актуальная версия фреймворка Webasyst.');
        }

        if (empty($params['MerchantLogin'])) {
            $params['MerchantLogin'] = 'demo';
        }
        if (empty($params['Language'])) {
            $params['Language'] = 'ru';
        }

        $url = '%sWebService/Service.asmx/%s?%s';
        $net = new waNet($options);
        try {

            $xml = $net->query(sprintf($url, self::$url, $service, http_build_query($params)));
        } catch (waException $ex) {
            if ($message = $net->getResponse(true)) {
                self::log(preg_replace('/payment$/', '', strtolower(__CLASS__)), $ex->getMessage());
                self::log(preg_replace('/payment$/', '', strtolower(__CLASS__)), $message);
                throw new waPaymentException($message);
            } else {
                throw $ex;
            }
        }
        if ($code = (int)$xml->Result->Code) {
            $message = (string)$xml->Result->Description;
            self::log(preg_replace('/payment$/', '', strtolower(__CLASS__)), $code.': '.$message);
            throw new waPaymentException($message);
        }

        return $xml;
    }

    private function getOperationState($invoice_id)
    {
        try {
            $params = array(
                'MerchantLogin' => $this->merchant_login,
                'InvoiceID' => $invoice_id,
                'Signature' => $this->buildInvoiceSignature($invoice_id),
            );
            $xml = self::queryXmlService('OpStateExt', $params);

            return array(
                'invoice_id' => (string)$invoice_id,
                'result_code' => (string)ifset($xml->Result->Code),
                'result_description' => (string)ifset($xml->Result->Description),
                'state_code' => (string)ifset($xml->State->Code),
                'state_description' => (string)ifset($xml->State->Description),
                'request_date' => (string)ifset($xml->State->RequestDate),
                'state_date' => (string)ifset($xml->State->StateDate),
                'payment_method' => (string)ifset($xml->Info->PaymentMethod->Code),
                'inc_curr_label' => (string)ifset($xml->Info->IncCurrLabel),
                'inc_sum' => (string)ifset($xml->Info->IncSum),
                'out_sum' => (string)ifset($xml->Info->OutSum),
                'op_key' => (string)ifset($xml->Info->OpKey),
            );
        } catch (Exception $ex) {
            $this->debugLog('operation_state_failure_error', array(
                'invoice_id' => (string)$invoice_id,
                'error' => $ex->getMessage(),
            ));
        }

        return null;
    }

    private function buildInvoiceSignature($invoice_id)
    {
        $password = $this->testmode ? $this->merchant_test_pass2 : $this->merchant_pass2;
        $hash_string = $this->merchant_login.':'.$invoice_id.':'.$password;

        switch ($this->hash) {
            case 'sha256':
                if (function_exists('hash') && function_exists('hash_algos') && in_array('sha256', hash_algos())) {
                    return hash($this->hash, $hash_string);
                }
                throw new waException('sha256 not supported');
            case 'sha1':
                return sha1($hash_string);
            case 'md5':
            default:
                return md5($hash_string);
        }
    }

    private function verifySign($request)
    {
        $this->initDebugConfig();
        $password = $this->testmode ? $this->merchant_test_pass2 : $this->merchant_pass2;
        if ($password) {
            $hash_string = $this->getCallbackHashBase($request);
            $request_testmode = ifset($request['Shp_wa_testmode'], ifset($request['shp_wa_testmode'], null));
            if (($request_testmode !== null) || $this->testmode) {
                if ((int)$this->testmode != $request_testmode) {
                    throw new waPaymentException('Invalid test mode request');
                }
            }

            switch ($this->hash) {
                case 'sha256':
                    if (function_exists('hash') && function_exists('hash_algos') && in_array('sha256', hash_algos())) {
                        $sign = hash($this->hash, $hash_string);
                    } else {
                        throw new waException('sha256 not supported');
                    }
                    break;
                case 'sha1':
                    $sign = sha1($hash_string);
                    break;
                case 'md5':
                default:
                    $sign = md5($hash_string);
                    break;
            }

            $sign = strtolower($sign);
            $server_sign = strtolower(ifempty($request['SignatureValue'], ''));
            if (empty($server_sign) || ($server_sign != $sign)) {
                $this->debugLog('callback_invalid_sign', array(
                    'order_id' => $this->order_id,
                    'expected_signature' => $sign,
                    'received_signature' => $server_sign,
                    'signature_base_masked' => $this->getCallbackHashBase($request, true),
                    'request' => $this->sanitizeForLog($request),
                ));
                throw new waPaymentException('Invalid sign');
            }
        } else {
            throw new waPaymentException('Empty payment password');
        }
    }

    protected static function log($module_id, $data)
    {
        if (!self::sendTelegramLog($module_id, $data)) {
            parent::log($module_id, $data);
        }
    }

    private function getCallbackHashBase($request, $mask_password = false)
    {
        $password = $this->testmode ? $this->merchant_test_pass2 : $this->merchant_pass2;
        if ($mask_password) {
            $password = $this->testmode ? '[merchant_test_pass2]' : '[merchant_pass2]';
        }

        $hash_string = ifempty($request['OutSum'], '').':'.ifempty($request['InvId'], '').':'.$password;
        $shp_params = $this->getRequestShpParams($request);
        foreach ($shp_params as $name => $value) {
            $hash_string .= ':'.$name.'='.$value;
        }

        return $hash_string;
    }

    private function getRequestShpParams($request)
    {
        $shp_params = array();
        foreach ((array)$request as $name => $value) {
            if (preg_match('/^shp_/i', $name)) {
                $shp_params[$name] = $value;
            }
        }

        if ($shp_params) {
            ksort($shp_params, SORT_STRING);
        }

        return $shp_params;
    }

    private function debugLog($event, array $data = array())
    {
        if (!self::$telegram_debug_enabled) {
            return;
        }

        self::log($this->getLogModuleId(), array(
            'event' => $event,
            'time' => date('c'),
            'host' => ifset($_SERVER['HTTP_HOST'], 'cli'),
            'uri' => ifset($_SERVER['REQUEST_URI'], ''),
            'data' => $data,
        ));
    }

    private function initDebugConfig()
    {
        self::$telegram_debug_enabled = !empty($this->telegram_debug);
        self::$telegram_bot_token = trim((string)$this->telegram_bot_token);
        self::$telegram_chat_id = trim((string)$this->telegram_chat_id);
    }

    private function getLogModuleId()
    {
        return preg_replace('/payment$/', '', strtolower(__CLASS__));
    }

    private function sanitizeForLog($data)
    {
        if (!is_array($data)) {
            return $data;
        }

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->sanitizeForLog($value);
            } elseif (in_array($key, array('Receipt'), true) && is_string($value)) {
                $data[$key] = array(
                    'length' => strlen($value),
                    'sha1' => sha1($value),
                    'preview' => substr($value, 0, 300),
                );
            } elseif (is_string($value) && strlen($value) > 500) {
                $data[$key] = substr($value, 0, 500).'...';
            }
        }

        return $data;
    }

    private static function sendTelegramLog($module_id, $data)
    {
        if (!self::$telegram_debug_enabled || !self::$telegram_bot_token || !self::$telegram_chat_id || !function_exists('curl_init')) {
            return false;
        }

        $message = self::formatTelegramLogMessage($module_id, $data);
        $url = sprintf('https://api.telegram.org/bot%s/sendMessage', self::$telegram_bot_token);
        $payload = http_build_query(array(
            'chat_id' => self::$telegram_chat_id,
            'text' => $message,
            'disable_web_page_preview' => '1',
        ), '', '&');

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: application/x-www-form-urlencoded'));
        $response = curl_exec($ch);
        $http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_error = curl_error($ch);
        curl_close($ch);

        return ($response !== false) && !$curl_error && ($http_code >= 200) && ($http_code < 300);
    }

    private static function formatTelegramLogMessage($module_id, $data)
    {
        $lines = array(
            '['.$module_id.'] '.date('Y-m-d H:i:s'),
        );

        if (is_string($data)) {
            $lines[] = $data;
        } else {
            $lines[] = var_export($data, true);
        }

        $message = implode("\n", $lines);
        if (function_exists('mb_substr')) {
            return mb_substr($message, 0, 3900, 'UTF-8');
        }

        return substr($message, 0, 3900);
    }

    /**
     * @param waOrder $order
     * @return string|null
     * @link http://docs.robokassa.ru/#6865
     */
    private function getReceiptData(waOrder $order)
    {
        $receipt = null;
        if ($this->receipt) {
            $receipt = array(
                'items' => array(),
            );
            if ($this->sno) {
                $receipt['sno'] = $this->sno;
            }

            foreach ($order->items as $item) {
                $item['amount'] = $item['price'] - ifset($item['discount'], 0.0);
                $receipt['items'][] = $this->formatReceiptItem($item);
            }

            #shipping
            if (strlen($order->shipping_name) || $order->shipping) {
                $item = array(
                    'name'     => mb_substr($order->shipping_name, 0, 64),
                    'quantity' => 1,
                    'amount'   => $order->shipping,
                    'tax_rate' => $order->shipping_tax_rate,
                    'type'     => 'shipping',
                );
                if ($order->shipping_tax_included !== null) {
                    $item['tax_included'] = $order->shipping_tax_included;
                }
                if (!($this->skip_zero_item && empty($item['amount']))) {
                    $receipt['items'][] = $this->formatReceiptItem($item);
                }
            }

            $receipt = waUtils::jsonEncode($receipt);
        }
        return $receipt;
    }

    private function formatReceiptItem($item)
    {
        switch (ifset($item['type'])) {
            case 'shipping':
                $item['payment_object_type'] = $this->payment_object_type_shipping;
                break;
            case 'service':
                $item['payment_object_type'] = $this->payment_object_type_service;
                break;
            case 'product':
            default:
                $item['payment_object_type'] = $this->payment_object_type_product;
                break;
        }

        return array(
            'name'           => mb_substr($item['name'], 0, 64),
            'sum'            => number_format(floatval($item['amount']) * $item['quantity'], 2, '.', ''),
            'quantity'       => $item['quantity'],
            'tax'            => $this->getTaxId($item),
            'payment_object' => $item['payment_object_type'],
            'payment_method' => $this->payment_method_type,
        );
    }

    private function getTaxId($item)
    {
        if (!isset($item['tax_rate'])) {
            $tax = 'none'; //без НДС;
        } else {
            $tax_included = (!isset($item['tax_included']) || !empty($item['tax_included']));
            $rate = ifset($item['tax_rate']);
            if (in_array($rate, array(null, false, ''), true)) {
                $rate = -1;
            }

            if (!$tax_included && $rate > 0) {
                throw new waPaymentException('Фискализация товаров с налогом, не включенным в стоимость, не поддерживается. Обратитесь к администратору магазина.');
            }

            // https://docs2.robokassa.ru/ru/fiscalization
            switch ($rate) {
                case 0:
                    $tax = 'vat0';//НДС по ставке 0%;
                    break;
                case 5:
                    if ($tax_included) {
                        $tax = 'vat5';// НДС по ставке 5%
                    } else {
                        $tax = 'vat105';// НДС чека по расчетной ставке 5/105
                    }
                    break;
                case 7:
                    if ($tax_included) {
                        $tax = 'vat7';// НДС по ставке 7%
                    } else {
                        $tax = 'vat107';// НДС чека по расчетной ставке 7/107
                    }
                    break;
                case 10:
                    if ($tax_included) {
                        $tax = 'vat10';//НДС чека по ставке 10%;
                    } else {
                        $tax = 'vat110';// НДС чека по расчетной ставке 10/110;
                    }
                    break;
                case 18: // неактуально в 2025?..
                    if ($tax_included) {
                        $tax = 'vat18';//НДС чека по ставке 18%;
                    } else {
                        $tax = 'vat118';// НДС чека по расчетной ставке 18/118.
                    }
                    break;
                case 20:
                    if ($tax_included) {
                        $tax = 'vat20';//НДС чека по ставке 20%;
                    } else {
                        $tax = 'vat120';// НДС чека по расчетной ставке 20/120.
                    }
                    break;
                case 22:
                    if ($tax_included) {
                        $tax = 'vat22';//НДС чека по ставке 22%;
                    } else {
                        $tax = 'vat122';// НДС чека по расчетной ставке 22/122.
                    }
                    break;
                default:
                    $tax = 'none';//без НДС;
                    break;
            }
        }
        return $tax;
    }
}
