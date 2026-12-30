<?php

declare(strict_types=1);

/**
 * Turmite crypto payments for FOSSBilling.
 *
 * @copyright Turmite (https://turmite.com)
 * @license https://opensource.org/license/mit MIT
 */

use FOSSBilling\InjectionAwareInterface;
use Pimple\Container;
use Turmite\FOSSBilling\Api;
use Turmite\FOSSBilling\ApiException;
use Turmite\FOSSBilling\Checkout;
use Turmite\FOSSBilling\InvoiceStore;
use Turmite\FOSSBilling\InvoiceUpdater;
use Turmite\FOSSBilling\Payment;
use Turmite\FOSSBilling\Signature;
use Turmite\FOSSBilling\TransactionLog;

foreach (['ApiException', 'Api', 'Signature', 'Payment', 'Action', 'Note', 'Decision', 'InvoiceStore', 'TransactionLog', 'InvoiceUpdater', 'Checkout'] as $turmiteClass) {
    require_once __DIR__ . '/src/' . $turmiteClass . '.php';
}

class Payment_Adapter_Turmite implements InjectionAwareInterface
{
    protected ?Container $di = null;

    /**
     * @param array<string, mixed> $config the settings of the gateway and the URLs that FOSSBilling adds
     */
    public function __construct(private readonly array $config)
    {
        // FOSSBilling makes the adapter to check the settings before it enables the gateway.
        foreach (['turmite_url' => 'Turmite URL', 'api_key' => 'API key', 'ipn_secret' => 'IPN secret'] as $key => $label) {
            if ($this->setting($key) === '') {
                throw new Payment_Exception('The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing', [':pay_gateway' => 'Turmite', ':missing' => $label], 4001);
            }
        }
        if (preg_match('~^https?://[^/\s?#]+[^\s?#]*$~Di', $this->setting('turmite_url')) !== 1) {
            throw new Payment_Exception('The Turmite URL must look like https://pay.example.com.', [], 4001);
        }
        if (preg_match('/^[\x21-\x7e]+$/D', $this->setting('api_key')) !== 1) {
            throw new Payment_Exception('The API key contains a space or a line break.', [], 4001);
        }
    }

    public function setDi(Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Container
    {
        return $this->di;
    }

    /**
     * @return array<string, mixed>
     */
    public static function getConfig(): array
    {
        return [
            'supports_one_time_payments' => true,
            'supports_subscriptions' => false,
            'description' => __trans('Clients pay with crypto on the invoice page of your Turmite server. Turmite sends payment updates to the callback URL below, so your Turmite server must be able to reach it. The test mode switch has no effect.'),
            'logo' => [
                'logo' => 'Turmite/logo.svg',
                'height' => '50px',
                'width' => '125px',
            ],
            'form' => [
                'turmite_url' => [
                    'text', [
                        'label' => __trans('Turmite URL'),
                        'description' => __trans('The site URL of your Turmite server, for example https://pay.example.com. It can have a path.'),
                        'required_when' => ['enabled' => true],
                    ],
                ],
                'api_key' => [
                    'password', [
                        'label' => __trans('API key'),
                        'description' => __trans('An API key of your Turmite project. It starts with tm_.'),
                        'required_when' => ['enabled' => true],
                        'secret' => true,
                    ],
                ],
                'ipn_secret' => [
                    'password', [
                        'label' => __trans('IPN secret'),
                        'description' => __trans('The IPN secret of the same project.'),
                        'required_when' => ['enabled' => true],
                        'secret' => true,
                    ],
                ],
            ],
        ];
    }

    /**
     * Sends the client to the Turmite invoice.
     */
    public function getHtml(mixed $api_admin, int $invoice_id, bool $subscription): string
    {
        $invoice = $this->di['db']->getExistingModelById('Invoice', $invoice_id, 'Invoice not found');
        if ($invoice->status !== Model_Invoice::STATUS_UNPAID) {
            return $this->message(__trans('This invoice is not open for payment.'));
        }

        $checkout = new Checkout(
            new Api($this->di['http_client'], $this->setting('turmite_url'), $this->setting('api_key')),
            new InvoiceStore($this->di['dbal']),
            new TransactionLog($this->di['dbal'], $this->gatewayId())
        );
        $fields = [
            'price_amount' => number_format($this->di['mod_service']('Invoice')->getTotalWithTax($invoice), 2, '.', ''),
            'price_currency' => strtolower((string) $invoice->currency),
            'order_id' => (string) $invoice->id,
            'order_description' => __trans('Invoice #:number', [':number' => $invoice->nr ? $invoice->serie . sprintf('%05s', $invoice->nr) : $invoice->id]),
            'ipn_callback_url' => (string) $this->config['notify_url'],
            // This page says that the invoice is not paid yet.
            'success_url' => (string) $this->config['thankyou_url'],
            'cancel_url' => (string) $this->config['cancel_url'],
        ];

        try {
            $url = $this->locked($invoice_id, 25, static fn (): string => $checkout->open($invoice_id, $fields));
        } catch (ApiException|RuntimeException $e) {
            $this->log(sprintf('Turmite made no invoice for invoice %d: %s (HTTP %d %s)', $invoice_id, $e->getMessage(), $e->getCode(), $e instanceof ApiException ? $e->errorCode : ''));

            return $this->message(__trans('The crypto payment could not start. Try again, or select a different payment method.'));
        }

        return sprintf(
            '<p><a class="btn btn-primary" href="%s">%s</a></p><script>window.location.replace(%s);</script>',
            htmlspecialchars($url, ENT_QUOTES),
            htmlspecialchars(__trans('Continue to the payment page'), ENT_QUOTES),
            json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Handles an IPN that ipn.php saved as a transaction. FOSSBilling uses the code of an exception as the HTTP status.
     *
     * @param array<string, mixed> $data
     */
    public function processTransaction(mixed $api_admin, int $id, array $data, int $gateway_id): void
    {
        $tx = $this->di['db']->getExistingModelById('Transaction', $id, 'Transaction not found');
        $body = (string) ($data['http_raw_post_data'] ?? '');
        $server = is_array($data['server'] ?? null) ? $data['server'] : [];
        $isAuthentic = Signature::verify(
            $body,
            (string) ($server['HTTP_X_TURMITE_TIMESTAMP'] ?? ''),
            (string) ($server['HTTP_X_TURMITE_SIGNATURE'] ?? ''),
            $this->setting('ipn_secret'),
            // FOSSBilling can process a saved IPN again later, so compare with the time when it arrived.
            strtotime((string) $tx->created_at) ?: 0
        );
        if (!$isAuthentic) {
            throw new Payment_Exception('The signature of the IPN is missing or wrong, or the clock of a server is wrong.', [], 401);
        }
        if (!is_array(json_decode($body, true))) {
            throw new Payment_Exception('The IPN is not JSON.', [], 400);
        }
        $payment = Payment::fromJson($body);
        if ($payment === null) {
            // A test event has no payment.
            $this->di['db']->trash($tx);

            return;
        }
        if (!$this->findInvoice($payment) instanceof Model_Invoice) {
            throw new Payment_Exception('The invoice of the IPN was not found.', [], 404);
        }

        // On PHP-FPM, ipn.php answers 200 before this method runs, so Turmite does not send a failed IPN again.
        $isAnswered = function_exists('fastcgi_finish_request') && $tx->status === Model_Transaction::STATUS_RECEIVED;
        foreach ($isAnswered ? [2, 10, 30, 0] : [0] as $delay) {
            try {
                $this->applyLocked($id, $payment, $gateway_id);

                return;
            } catch (Throwable $e) {
                $this->log(sprintf('The IPN of Turmite payment %s failed: %s', $payment->id, $e->getMessage()));
                sleep($delay);
            }
        }

        // Without PHP-FPM, Turmite sends the IPN again after this answer. The merchant can also process the transaction again.
        throw new Payment_Exception('The IPN could not be processed.', [], 500);
    }

    private function applyLocked(int $id, Payment $payment, int $gatewayId): void
    {
        $this->locked((int) $payment->orderId, 10, function () use ($id, $payment, $gatewayId): void {
            // Another request can have changed both while this one waited for the lock.
            $tx = $this->di['db']->findOne('Transaction', 'id = ?', [$id]);
            $invoice = $this->findInvoice($payment);
            if ($tx instanceof Model_Transaction && $invoice instanceof Model_Invoice && $tx->status !== Model_Transaction::STATUS_PROCESSED) {
                (new InvoiceUpdater($this->di, $gatewayId))->apply($tx, $invoice, $payment);
            }
        });
    }

    private function findInvoice(Payment $payment): ?Model_Invoice
    {
        $invoice = preg_match('/^\d{1,18}$/D', $payment->orderId) === 1 ? $this->di['db']->findOne('Invoice', 'id = ?', [$payment->orderId]) : null;

        return $invoice instanceof Model_Invoice ? $invoice : null;
    }

    /**
     * Runs the task while no other request works on the same invoice.
     *
     * @template T
     *
     * @param callable(): T $task
     *
     * @return T
     */
    private function locked(int $invoiceId, int $timeout, callable $task): mixed
    {
        // MySQL locks have one name space for all databases of the server.
        $name = 'turmite:' . substr(hash('sha256', $this->di['dbal']->getDatabase() . ':' . $invoiceId), 0, 48);
        if ((int) $this->di['dbal']->fetchOne('SELECT GET_LOCK(?, ?)', [$name, $timeout]) !== 1) {
            throw new RuntimeException('Invoice ' . $invoiceId . ' is locked by another request.');
        }

        try {
            return $task();
        } finally {
            $this->di['dbal']->fetchOne('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }

    private function message(string $text): string
    {
        return sprintf(
            '<p role="alert">%s</p><p><a class="btn btn-primary" href="%s">%s</a></p>',
            htmlspecialchars($text, ENT_QUOTES),
            htmlspecialchars((string) $this->config['invoice_url'], ENT_QUOTES),
            htmlspecialchars(__trans('Back to the invoice'), ENT_QUOTES)
        );
    }

    private function log(string $message): void
    {
        // The logger formats its first argument when it gets more than one.
        $this->di['logger']->setChannel('billing')->error('%s', $message);
    }

    private function gatewayId(): int
    {
        return (int) ($this->config['gateway_id'] ?? 0);
    }

    private function setting(string $key): string
    {
        $value = $this->config[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }
}
