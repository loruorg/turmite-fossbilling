<?php

declare(strict_types=1);

namespace Turmite\FOSSBilling;

/**
 * Decides what an IPN changes. It has no side effects.
 */
final class Decision
{
    /**
     * @param string[] $mismatch fields of the IPN that do not agree with the invoice
     */
    private function __construct(
        public readonly Action $action,
        public readonly Note $note = Note::None,
        public readonly array $mismatch = [],
    ) {
    }

    /**
     * @param string|null $amount price of the Turmite invoice, null when the FOSSBilling invoice has no such Turmite invoice
     * @param string $currency currency code of the FOSSBilling invoice
     * @param string $invoiceStatus status of the FOSSBilling invoice
     * @param bool $credited the money of this payment is on the balance of the client, or paid the invoice
     * @param Payment[] $earlier the earlier IPNs of this payment
     */
    public static function make(Payment $payment, ?string $amount, string $currency, string $invoiceStatus, bool $credited, array $earlier): self
    {
        $mismatch = [];
        if ($amount === null) {
            $mismatch[] = 'invoice_id';
        }
        if (strtolower($payment->priceCurrency) !== strtolower($currency)) {
            $mismatch[] = 'price_currency';
        }
        if ($amount !== null && (!is_numeric($payment->priceAmount) || (float) $payment->priceAmount !== (float) $amount)) {
            $mismatch[] = 'price_amount';
        }
        if ($mismatch) {
            return new self(Action::Reject, mismatch: $mismatch);
        }

        if (in_array($payment->status, ['waiting', 'confirming', 'confirmed'], true)) {
            return new self(Action::Drop);
        }

        $finishedBefore = false;
        $seen = '';
        foreach ($earlier as $event) {
            if ($event->status === $payment->status && $event->actuallyPaid === $payment->actuallyPaid) {
                return new self(Action::Drop);
            }
            $finishedBefore = $finishedBefore || $event->status === 'finished';
            $seen = max($seen, $event->updatedAt);
        }
        // Turmite repeats a failed IPN for two days, so an old status can arrive after a newer one.
        if (strcmp($payment->updatedAt, $seen) < 0) {
            return new self(Action::Record, Note::Late);
        }

        return match ($payment->status) {
            'finished' => match (true) {
                $finishedBefore => new self(Action::Record, Note::More),
                // An error stopped the first try after the credit.
                $credited => new self(Action::Credit),
                $invoiceStatus === 'paid' => new self(Action::Credit, Note::Double),
                $invoiceStatus !== 'unpaid' => new self(Action::Credit, Note::Closed),
                default => new self(Action::Credit),
            },
            'partially_paid' => new self(Action::Record, $credited ? Note::None : Note::Partial),
            'refunded' => new self($credited ? Action::Refund : Action::Record),
            default => new self(Action::Record),
        };
    }
}
