<?php

declare(strict_types=1);

namespace Turmite\FOSSBilling;

/**
 * Finds or makes the Turmite invoice of a FOSSBilling invoice.
 */
final class Checkout
{
    public function __construct(private readonly Api $api, private readonly InvoiceStore $store, private readonly TransactionLog $log)
    {
    }

    /**
     * @param array<string, string> $fields the fields of POST /v1/invoice
     *
     * @return string the page where the customer pays
     *
     * @throws ApiException
     */
    public function open(int $invoiceId, array $fields): string
    {
        // The customer can come back to pay the rest, or can open the page again. A second Turmite invoice could take the money two times.
        $last = $this->store->latest($invoiceId);
        if ($last !== null
            && ($last['connection'] ?? null) === $this->api->connection()
            && ($last['amount'] ?? null) === $fields['price_amount']
            && $this->takesMoney($invoiceId, $last)
        ) {
            return (string) $last['url'];
        }

        $created = $this->api->createInvoice($fields);
        $this->store->add($invoiceId, $created + ['amount' => $fields['price_amount'], 'connection' => $this->api->connection()]);

        return $created['url'];
    }

    /**
     * True while the customer can pay on the page of this Turmite invoice.
     *
     * @param array<string, mixed> $invoice
     */
    private function takesMoney(int $invoiceId, array $invoice): bool
    {
        $status = [];
        $payments = $this->log->ofTurmiteInvoice($invoiceId, (string) $invoice['id']);
        // IPNs can arrive in the wrong order, so the update time decides which status of a payment is the last one.
        usort($payments, static fn (Payment $a, Payment $b): int => strcmp($a->updatedAt, $b->updatedAt));
        foreach ($payments as $payment) {
            $status[$payment->id] = $payment->status;
            if (in_array($payment->status, ['finished', 'refunded'], true)) {
                return false;
            }
        }
        // Turmite keeps an invoice open while a payment of it has funds.
        if (in_array('partially_paid', $status, true)) {
            return true;
        }

        return is_string($invoice['expires_at'] ?? null) && strtotime($invoice['expires_at']) > time() + 300;
    }
}
