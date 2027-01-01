<?php

namespace App\Services\Sunat;

use App\Contracts\SunatGateway;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use Illuminate\Support\Facades\Storage;

final class FakeSunatGateway implements SunatGateway
{
    public function issue(InvoiceDraft $draft, Invoice $invoice): array
    {
        $draft->loadMissing('company');
        $documentType = (string) ($invoice->document_type ?: $draft->document_type ?: '01');
        $name = $draft->company->ruc.'-'.$documentType.'-'.$invoice->series.'-'.$invoice->correlative;
        $directory = 'companies/'.$draft->company_id.'/invoices/'.$invoice->id;
        $xmlPath = $directory.'/'.$name.'.xml';
        $cdrPath = $directory.'/R-'.$name.'.json';

        Storage::disk('local')->put($xmlPath, $this->fakeXml($draft, $invoice));
        Storage::disk('local')->put($cdrPath, json_encode([
            'code' => '0',
            'description' => 'MODO DEMOSTRACIÓN: comprobante aceptado localmente.',
            'notes' => [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return [
            'status' => 'accepted',
            'code' => '0',
            'message' => 'Modo demostración: comprobante aceptado localmente.',
            'notes' => ['No fue enviada a SUNAT porque esta empresa usa el modo fake.'],
            'xml_path' => $xmlPath,
            'cdr_path' => $cdrPath,
        ];
    }

    public function issueCreditNote(CreditNote $creditNote): array
    {
        $creditNote->loadMissing(['company', 'invoice', 'items']);
        $name = $creditNote->company->ruc.'-07-'.$creditNote->series.'-'.$creditNote->correlative;
        $directory = 'companies/'.$creditNote->company_id.'/credit-notes/'.$creditNote->id;
        $xmlPath = $directory.'/'.$name.'.xml';
        $cdrPath = $directory.'/R-'.$name.'.json';

        Storage::disk('local')->put($xmlPath, $this->fakeCreditNoteXml($creditNote));
        Storage::disk('local')->put($cdrPath, json_encode([
            'code' => '0',
            'description' => 'MODO DEMOSTRACIÓN: nota de crédito aceptada localmente.',
            'notes' => [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return [
            'status' => 'accepted',
            'code' => '0',
            'message' => 'Modo demostración: nota de crédito aceptada localmente.',
            'notes' => ['No fue enviada a SUNAT porque esta empresa usa el modo fake.'],
            'xml_path' => $xmlPath,
            'cdr_path' => $cdrPath,
        ];
    }

    public function consultCreditNote(CreditNote $creditNote): array
    {
        // The company may have sent it for real before it was moved to demo mode.
        return ['status' => $creditNote->sunat_environment === 'production' ? 'unknown' : 'not_registered'];
    }

    private function fakeXml(InvoiceDraft $draft, Invoice $invoice): string
    {
        $documentType = (string) ($invoice->document_type ?: $draft->document_type ?: '01');
        $customerDocumentType = $draft->customer_document_type !== null
            ? (string) $draft->customer_document_type
            : ($documentType === '03' ? '0' : '6');
        $anonymous = $documentType === '03' && $customerDocumentType === '0';
        $customerDocument = $anonymous ? '-' : (string) $draft->customer_ruc;
        $customerName = $anonymous ? 'CLIENTE VARIOS' : (string) $draft->customer_name;
        $customer = htmlspecialchars($customerName, ENT_XML1);
        $terms = htmlspecialchars(json_encode(\App\Services\InvoicePaymentTerms::attributes([], $draft), JSON_THROW_ON_ERROR), ENT_XML1);

        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<Invoice demo="true" documentType="{$documentType}">
  <ID>{$invoice->series}-{$invoice->correlative}</ID>
  <CustomerDocument type="{$customerDocumentType}">{$customerDocument}</CustomerDocument>
  <CustomerName>{$customer}</CustomerName>
  <PaymentTerms>{$terms}</PaymentTerms>
  <TaxableAmount>{$draft->subtotal}</TaxableAmount>
  <TaxAmount>{$draft->igv}</TaxAmount>
  <PayableAmount>{$draft->total}</PayableAmount>
</Invoice>
XML;
    }

    private function fakeCreditNoteXml(CreditNote $creditNote): string
    {
        $reason = htmlspecialchars($creditNote->reason_description, ENT_XML1);
        $lines = $creditNote->items->map(function ($item): string {
            $description = htmlspecialchars($item->description, ENT_XML1);

            return "  <CreditNoteLine quantity=\"{$item->quantity}\" total=\"{$item->line_total}\">{$description}</CreditNoteLine>";
        })->implode("\n");

        $terms = $creditNote->outstanding_amount === null ? '' : '  <PaymentTerms>'.htmlspecialchars(json_encode([
            'outstanding_amount' => $creditNote->outstanding_amount, 'installments' => $creditNote->installments,
        ], JSON_THROW_ON_ERROR), ENT_XML1)."</PaymentTerms>\n";

        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<CreditNote demo="true">
  <ID>{$creditNote->series}-{$creditNote->correlative}</ID>
  <AffectedDocument>{$creditNote->invoice->number}</AffectedDocument>
  <Reason code="{$creditNote->reason_code}">{$reason}</Reason>
  <TaxableAmount>{$creditNote->subtotal}</TaxableAmount>
  <TaxAmount>{$creditNote->igv}</TaxAmount>
  <PayableAmount>{$creditNote->total}</PayableAmount>
{$terms}{$lines}
</CreditNote>
XML;
    }
}
