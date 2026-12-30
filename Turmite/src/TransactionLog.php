<?php

declare(strict_types=1);

namespace Turmite\FOSSBilling;

use Doctrine\DBAL\Connection;

/**
 * The IPNs that FOSSBilling saved as transactions of this gateway.
 */
final class TransactionLog
{
    public function __construct(private readonly Connection $db, private readonly int $gatewayId)
    {
    }

    /**
     * @return Payment[] the processed IPNs of a payment, without the given transaction
     */
    public function ofPayment(string $paymentId, int $withoutId): array
    {
        return self::payments($this->db->fetchFirstColumn(
            'SELECT ipn FROM transaction WHERE gateway_id = ? AND txn_id = ? AND id <> ? AND status = ? ORDER BY id',
            [$this->gatewayId, $paymentId, $withoutId, \Model_Transaction::STATUS_PROCESSED]
        ));
    }

    /**
     * @return Payment[] the processed IPNs of all payments of a Turmite invoice
     */
    public function ofTurmiteInvoice(int $invoiceId, string $turmiteId): array
    {
        $payments = self::payments($this->db->fetchFirstColumn(
            'SELECT ipn FROM transaction WHERE gateway_id = ? AND invoice_id = ? AND status = ? ORDER BY id',
            [$this->gatewayId, $invoiceId, \Model_Transaction::STATUS_PROCESSED]
        ));

        return array_values(array_filter($payments, static fn (Payment $payment): bool => $payment->invoiceId === $turmiteId));
    }

    public function isRejected(Payment $payment, int $withoutId): bool
    {
        return $this->db->fetchOne(
            'SELECT 1 FROM transaction WHERE gateway_id = ? AND txn_id = ? AND txn_status = ? AND id <> ? AND status = ?',
            [$this->gatewayId, $payment->id, $payment->status, $withoutId, \Model_Transaction::STATUS_ERROR]
        ) !== false;
    }

    /**
     * True when the money of a payment was added to the balance of the client, also when an error came after that.
     */
    public function isCredited(string $paymentId): bool
    {
        return $this->db->fetchOne(
            'SELECT 1 FROM client_balance b JOIN transaction t ON b.rel_id = t.id WHERE b.type = ? AND t.gateway_id = ? AND t.txn_id = ?',
            ['transaction', $this->gatewayId, $paymentId]
        ) !== false;
    }

    public function hasCredit(int $transactionId): bool
    {
        return $this->db->fetchOne('SELECT 1 FROM client_balance WHERE type = ? AND rel_id = ?', ['transaction', (string) $transactionId]) !== false;
    }

    /**
     * True when the balance of the client already paid for an invoice.
     */
    public function isCharged(int $invoiceId): bool
    {
        return $this->db->fetchOne('SELECT 1 FROM client_balance WHERE type = ? AND rel_id = ? AND amount < 0', ['invoice', (string) $invoiceId]) !== false;
    }

    /**
     * @param mixed[] $ipns
     *
     * @return Payment[]
     */
    private static function payments(array $ipns): array
    {
        $payments = array_map(static function (mixed $ipn): ?Payment {
            $data = json_decode((string) $ipn, true);

            return is_array($data) ? Payment::fromJson((string) ($data['http_raw_post_data'] ?? '')) : null;
        }, $ipns);

        return array_values(array_filter($payments));
    }
}
