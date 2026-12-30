<?php

declare(strict_types=1);

namespace Turmite\FOSSBilling;

use Doctrine\DBAL\Connection;

/**
 * The Turmite invoices of the FOSSBilling invoices, in the table that FOSSBilling has for the data of extensions.
 */
final class InvoiceStore
{
    private const string EXTENSION = 'turmite';

    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * @param array{id: string, url: string, expires_at: ?string, amount: string, connection: string} $invoice
     */
    public function add(int $invoiceId, array $invoice): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->insert('extension_meta', [
            'extension' => self::EXTENSION,
            'rel_type' => 'invoice',
            'rel_id' => (string) $invoiceId,
            'meta_key' => $invoice['id'],
            'meta_value' => json_encode($invoice, JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $invoiceId, string $turmiteId): ?array
    {
        return self::read($this->db->fetchOne(
            'SELECT meta_value FROM extension_meta WHERE extension = ? AND rel_type = ? AND rel_id = ? AND meta_key = ?',
            [self::EXTENSION, 'invoice', (string) $invoiceId, $turmiteId]
        ));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function latest(int $invoiceId): ?array
    {
        return self::read($this->db->fetchOne(
            'SELECT meta_value FROM extension_meta WHERE extension = ? AND rel_type = ? AND rel_id = ? ORDER BY id DESC LIMIT 1',
            [self::EXTENSION, 'invoice', (string) $invoiceId]
        ));
    }

    /**
     * Remembers which payment paid the FOSSBilling invoice, for a later refund.
     */
    public function setPaidBy(int $invoiceId, string $turmiteId, string $paymentId): void
    {
        $invoice = $this->find($invoiceId, $turmiteId) ?? [];
        $invoice['paid_by'] = $paymentId;
        $this->db->update(
            'extension_meta',
            ['meta_value' => json_encode($invoice, JSON_THROW_ON_ERROR), 'updated_at' => date('Y-m-d H:i:s')],
            ['extension' => self::EXTENSION, 'rel_type' => 'invoice', 'rel_id' => (string) $invoiceId, 'meta_key' => $turmiteId]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function read(mixed $json): ?array
    {
        $invoice = is_string($json) ? json_decode($json, true) : null;

        return is_array($invoice) ? $invoice : null;
    }
}
