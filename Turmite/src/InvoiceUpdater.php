<?php

declare(strict_types=1);

namespace Turmite\FOSSBilling;

/**
 * Applies a payment update to a FOSSBilling invoice. The caller holds the lock of the invoice.
 *
 * FOSSBilling keeps the money of a payment on the balance of the client and pays the invoice from it.
 */
final class InvoiceUpdater
{
    private readonly TransactionLog $log;
    private readonly InvoiceStore $store;

    public function __construct(private readonly \Pimple\Container $di, int $gatewayId)
    {
        $this->log = new TransactionLog($di['dbal'], $gatewayId);
        $this->store = new InvoiceStore($di['dbal']);
    }

    public function apply(\Model_Transaction $tx, \Model_Invoice $invoice, Payment $payment): void
    {
        $amount = $this->store->find((int) $invoice->id, $payment->invoiceId)['amount'] ?? null;
        $decision = Decision::make(
            $payment,
            is_string($amount) ? $amount : null,
            (string) $invoice->currency,
            (string) $invoice->status,
            $this->log->isCredited($payment->id),
            $this->log->ofPayment($payment->id, (int) $tx->id)
        );
        if ($decision->action === Action::Drop || ($decision->action === Action::Reject && $this->log->isRejected($payment, (int) $tx->id))) {
            $this->drop($tx);

            return;
        }

        $tx->invoice_id = $invoice->id;
        $tx->txn_id = $payment->id;
        $tx->txn_status = $payment->status;
        $tx->type = \Payment_Transaction::TXTYPE_PAYMENT;
        $tx->currency = $invoice->currency;
        $tx->amount = 0;
        $this->save($tx);

        $note = match ($decision->action) {
            Action::Credit => $this->credit($tx, $invoice, $payment, (string) $amount, $decision->note),
            Action::Refund => $this->refund($tx, $invoice, $payment, (string) $amount),
            default => $decision->note,
        };
        $text = $decision->action === Action::Reject
            ? __trans('The payment does not agree with the invoice: :fields. Examine it in Turmite.', [':fields' => implode(', ', $decision->mismatch)])
            : $note->text();

        $tx->note = trim(__trans('Turmite payment :id: :paid of :due :currency received.', [
            ':id' => $payment->id,
            ':paid' => $payment->actuallyPaid,
            ':due' => $payment->payAmount,
            ':currency' => strtoupper($payment->payCurrency),
        ]) . ($payment->payinHash === '' ? '' : ' ' . __trans('Transaction :hash.', [':hash' => $payment->payinHash])) . ' ' . $text);
        $tx->status = $decision->action === Action::Reject ? \Model_Transaction::STATUS_ERROR : \Model_Transaction::STATUS_PROCESSED;
        $tx->error = $decision->action === Action::Reject ? $text : null;
        // The transaction list of FOSSBilling shows this code in place of the status. The other codes are those of the HTTP answers.
        $tx->error_code = $decision->action === Action::Reject ? 409 : null;
        $this->save($tx);

        if ($text !== '' && $note !== Note::Late) {
            $this->di['mod_service']('Invoice')->addNote(
                $this->reload($invoice),
                __trans('Turmite payment :id (:status): :note', [':id' => $payment->id, ':status' => $payment->status, ':note' => $text])
            );
        }
    }

    /**
     * Each step can run again after an error.
     */
    private function credit(\Model_Transaction $tx, \Model_Invoice $invoice, Payment $payment, string $amount, Note $note): Note
    {
        $tx->amount = $amount;
        $this->save($tx);

        $isSecondTry = $this->log->isCredited($payment->id);
        if (!$isSecondTry) {
            $this->di['mod_service']('Client')->addFunds(
                $this->di['db']->getExistingModelById('Client', $invoice->client_id, 'Client not found'),
                $amount,
                __trans('Turmite payment :id', [':id' => $payment->id]),
                ['type' => 'transaction', 'rel_id' => $tx->id]
            );
        }
        if ($invoice->status !== \Model_Invoice::STATUS_UNPAID) {
            return $note;
        }

        $service = $this->di['mod_service']('Invoice');
        if ($service->isInvoiceTypeDeposit($invoice)) {
            // The money of such an invoice stays on the balance.
            if (round($service->getTotalWithTax($invoice), 2) <= (float) $amount) {
                $service->markAsPaid($invoice);
            }
        } elseif ($isSecondTry && $this->log->isCharged((int) $invoice->id)) {
            // FOSSBilling charges the balance before it marks the invoice as paid, and the first try stopped between the two.
            $service->markAsPaid($invoice, false, true);
        } else {
            if (!$invoice->approved) {
                $service->approveInvoice($invoice, ['use_credits' => false]);
            }
            $service->payInvoiceWithCredits($invoice);
        }
        if ($this->reload($invoice)->status !== \Model_Invoice::STATUS_PAID) {
            return Note::Short;
        }
        $this->store->setPaidBy((int) $invoice->id, $payment->invoiceId, $payment->id);

        return $note;
    }

    /**
     * FOSSBilling makes a credit note, a negative invoice or nothing, as the merchant selected in its settings.
     */
    private function refund(\Model_Transaction $tx, \Model_Invoice $invoice, Payment $payment, string $amount): Note
    {
        $tx->type = \Payment_Transaction::TXTYPE_REFUND;
        $tx->amount = $amount;
        $paidBy = $this->store->find((int) $invoice->id, $payment->invoiceId)['paid_by'] ?? null;
        if ($paidBy !== $payment->id || $invoice->status !== \Model_Invoice::STATUS_PAID) {
            return Note::RefundedBalance;
        }
        $this->di['mod_service']('Invoice')->refundInvoice($invoice, __trans('Turmite payment :id', [':id' => $payment->id]));

        return Note::Refunded;
    }

    private function drop(\Model_Transaction $tx): void
    {
        if (!$this->log->hasCredit((int) $tx->id)) {
            $this->di['db']->trash($tx);

            return;
        }
        $tx->status = \Model_Transaction::STATUS_PROCESSED;
        $tx->error = null;
        $tx->error_code = null;
        $this->save($tx);
    }

    private function save(\Model_Transaction $tx): void
    {
        $tx->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($tx);
    }

    private function reload(\Model_Invoice $invoice): \Model_Invoice
    {
        return $this->di['db']->getExistingModelById('Invoice', $invoice->id, 'Invoice not found');
    }
}
