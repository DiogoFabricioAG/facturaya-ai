<?php

namespace App\Services\Sunat;

use App\Contracts\SunatGateway;
use App\Http\Requests\StoreCreditNoteRequest;
use App\Models\Company as StoredCompany;
use App\Models\CreditNote as StoredCreditNote;
use App\Models\Invoice as StoredInvoice;
use App\Models\InvoiceDraft;
use App\Services\AmountInWords;
use App\Services\BoletaCustomerPolicy;
use App\Services\CompanyCertificateStore;
use DateTime;
use DateTimeZone;
use Greenter\Model\Client\Client;
use Greenter\Model\Company\Address;
use Greenter\Model\Company\Company;
use Greenter\Model\Response\BillResult;
use Greenter\Model\Sale\FormaPagos\FormaPagoContado;
use Greenter\Model\Sale\FormaPagos\FormaPagoCredito;
use Greenter\Model\Sale\Cuota;
use Greenter\Model\Sale\Invoice;
use Greenter\Model\Sale\Legend;
use Greenter\Model\Sale\Note;
use Greenter\Model\Sale\SaleDetail;
use Greenter\Ws\Services\ConsultCdrService;
use Greenter\Ws\Services\SunatEndpoints;
use Greenter\Ws\Services\WsdlProvider;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class GreenterSunatGateway implements SunatGateway
{
    public function __construct(
        private readonly AmountInWords $amountInWords,
        private readonly CompanyCertificateStore $certificates,
        private readonly BoletaCustomerPolicy $boletaCustomerPolicy,
    ) {}

    public function issue(InvoiceDraft $draft, StoredInvoice $invoice): array
    {
        $draft->loadMissing(['items', 'company']);
        $company = $draft->company;
        $see = $this->makeSee($company);
        $greenterInvoice = $this->makeInvoice($draft, $invoice, $company);
        $result = $see->send($greenterInvoice);
        $directory = 'companies/'.$company->id.'/invoices/'.$invoice->id;
        $xmlPath = $directory.'/'.$greenterInvoice->getName().'.xml';

        Storage::disk('local')->put($xmlPath, (string) $see->getFactory()->getLastXml());

        if ($result === null || ! $result->isSuccess()) {
            $error = $result?->getError();

            $this->logRejectedTransport($see, $company, $invoice->number, $error?->getCode(), $error?->getMessage());

            return [
                'status' => 'error',
                'code' => (string) ($error?->getCode() ?? 'CONNECTION_ERROR'),
                'message' => (string) ($error?->getMessage() ?? 'SUNAT no devolvió una respuesta.'),
                'notes' => [],
                'xml_path' => $xmlPath,
                'cdr_path' => null,
            ];
        }

        $cdr = $result->getCdrResponse();
        $code = (int) $cdr->getCode();
        $cdrPath = $directory.'/R-'.$greenterInvoice->getName().'.zip';
        $cdrZip = $result->getCdrZip();

        if ($cdrZip === null) {
            throw new RuntimeException('SUNAT aceptó la operación, pero Greenter no devolvió el CDR.');
        }

        Storage::disk('local')->put($cdrPath, $cdrZip);

        return [
            'status' => $code === 0 ? 'accepted' : ($code >= 2000 && $code <= 3999 ? 'rejected' : 'error'),
            'code' => (string) $code,
            'message' => (string) $cdr->getDescription(),
            'notes' => array_values($cdr->getNotes() ?? []),
            'xml_path' => $xmlPath,
            'cdr_path' => $cdrPath,
        ];
    }

    public function issueCreditNote(StoredCreditNote $creditNote): array
    {
        try {
            $creditNote->loadMissing(['items', 'invoice.draft', 'company']);
            $company = $creditNote->company;
            $see = $this->makeSee($company);
            $greenterNote = $this->makeCreditNote($creditNote, $company);
            $xml = (string) $see->getXmlSigned($greenterNote);
            $xmlPath = $this->creditNotePath($creditNote).'.xml';
            Storage::disk('local')->put($xmlPath, $xml);
        } catch (Throwable $exception) {
            throw new CreditNoteNotSent($exception->getMessage(), previous: $exception);
        }

        // From here on SUNAT may have the note, whatever fails.
        $result = $see->sendXml(Note::class, $greenterNote->getName(), $xml);

        if ($result === null || ! $result->isSuccess()) {
            $error = $result?->getError();
            $code = (string) ($error?->getCode() ?? 'CONNECTION_ERROR');

            $this->logRejectedTransport($see, $company, $creditNote->number, $error?->getCode(), $error?->getMessage());

            return [
                'status' => StoredCreditNote::provesNotIssued($code) ? 'error' : 'unknown',
                'code' => $code,
                'message' => (string) ($error?->getMessage() ?? 'SUNAT no devolvió una respuesta.'),
                'notes' => [],
                'xml_path' => $xmlPath,
                'cdr_path' => null,
            ];
        }

        return $this->creditNoteCdr($creditNote, $result);
    }

    public function consultCreditNote(StoredCreditNote $creditNote): array
    {
        // SUNAT has no consultation service for beta, and a beta note has no fiscal effect: the same number is sent again.
        if ($creditNote->sunat_environment !== 'production') {
            return ['status' => 'not_registered'];
        }

        $company = $creditNote->company;
        $client = app()->makeWith(DiagnosticSoapClient::class, ['wsdl' => WsdlProvider::getConsultPath()]);
        $client->setCredentials($company->ruc.$company->sol_user, (string) $company->sol_password);
        $client->setService(SunatEndpoints::FE_CONSULTA_CDR);
        $result = (new ConsultCdrService)->setClient($client)
            ->getStatusCdr($company->ruc, '07', $creditNote->series, (int) $creditNote->correlative);

        if ($result->getCdrZip()) {
            return $this->creditNoteCdr($creditNote, $result);
        }

        $code = $result->getCode() ?? $result->getError()?->getCode();
        $message = $result->getMessage() ?? $result->getError()?->getMessage();

        // «0011» with «no existe» is how SUNAT is expected to say it does not have it: still to be confirmed with a
        // real answer. Anything else settles nothing.
        return [
            'status' => $code === '0011' && preg_match('/no\s+existe/i', (string) $message) === 1 ? 'not_registered' : 'unknown',
            'code' => $code,
            'message' => $message,
        ];
    }

    /** What the CDR says: 0 or an observation (4000 and up) is accepted, 2000 to 3999 is rejected. */
    private function creditNoteCdr(StoredCreditNote $creditNote, BillResult $result): array
    {
        $cdr = $result->getCdrResponse();
        $code = (string) $cdr?->getCode();

        if (! ctype_digit($code) || ! $result->getCdrZip()) {
            throw new RuntimeException('SUNAT respondió por la nota de crédito, pero su CDR no se pudo leer.');
        }

        $xmlPath = $this->creditNotePath($creditNote).'.xml';
        $cdrPath = $this->creditNotePath($creditNote, 'R-').'.zip';
        Storage::disk('local')->put($cdrPath, $result->getCdrZip());

        return [
            'status' => match (true) {
                (int) $code === 0, (int) $code >= 4000 => 'accepted',
                (int) $code >= 2000 => 'rejected',
                default => StoredCreditNote::provesNotIssued($code) ? 'error' : 'unknown',
            },
            'code' => (int) $code === 0 ? '0' : $code,
            'message' => (string) $cdr->getDescription(),
            'notes' => array_values($cdr->getNotes() ?? []),
            'xml_path' => Storage::disk('local')->exists($xmlPath) ? $xmlPath : null,
            'cdr_path' => $cdrPath,
        ];
    }

    private function creditNotePath(StoredCreditNote $creditNote, string $prefix = ''): string
    {
        return 'companies/'.$creditNote->company_id.'/credit-notes/'.$creditNote->id.'/'.$prefix
            .$creditNote->company->ruc.'-07-'.$creditNote->series.'-'.$creditNote->correlative;
    }

    private function makeSee(StoredCompany $company): DiagnosticSee
    {
        if (! $company->hasSunatCredentials()) {
            throw new RuntimeException('La empresa no tiene certificado, usuario SOL y contraseña SOL completos.');
        }

        $see = new DiagnosticSee;
        $see->setCertificate($this->certificates->read($company));
        $see->setService(
            $company->sunat_environment === 'production'
                ? SunatEndpoints::FE_PRODUCCION
                : SunatEndpoints::FE_BETA,
        );
        $see->setClaveSOL(
            $company->ruc,
            (string) $company->sol_user,
            (string) $company->sol_password,
        );

        return $see;
    }

    private function logRejectedTransport(
        DiagnosticSee $see,
        StoredCompany $company,
        string $documentNumber,
        string|int|null $code,
        ?string $message,
    ): void {
        Log::warning('SUNAT rejected the electronic document transport', [
            'company_id' => $company->id,
            'document_number' => $documentNumber,
            'environment' => $company->sunat_environment,
            'sunat_code' => (string) ($code ?? 'CONNECTION_ERROR'),
            'sunat_message' => (string) ($message ?? 'SUNAT no devolvió una respuesta.'),
            'transport' => $see->transportDiagnostics(),
        ]);
    }

    private function makeInvoice(InvoiceDraft $draft, StoredInvoice $storedInvoice, StoredCompany $storedCompany): Invoice
    {
        \App\Services\InvoicePaymentTerms::validate($draft);
        $address = (new Address)
            ->setUbigueo($storedCompany->ubigeo)
            ->setDepartamento($storedCompany->department)
            ->setProvincia($storedCompany->province)
            ->setDistrito($storedCompany->district)
            ->setUrbanizacion('-')
            ->setDireccion($storedCompany->address)
            ->setCodLocal('0000');

        $company = (new Company)
            ->setRuc($storedCompany->ruc)
            ->setRazonSocial($storedCompany->legal_name)
            ->setNombreComercial($storedCompany->trade_name ?: $storedCompany->legal_name)
            ->setAddress($address);

        $documentType = (string) ($storedInvoice->document_type ?: $draft->document_type ?: '01');
        $client = $this->makeClient($draft, $documentType);

        $details = $draft->items->map(fn ($item) => (new SaleDetail)
            ->setCodProducto('ITEM-'.str_pad((string) $item->position, 3, '0', STR_PAD_LEFT))
            ->setUnidad('NIU')
            ->setCantidad((float) $item->quantity)
            ->setMtoValorUnitario((float) $item->unit_value)
            ->setDescripcion($item->description)
            ->setMtoBaseIgv((float) $item->line_base)
            ->setPorcentajeIgv(18.00)
            ->setIgv((float) $item->igv)
            ->setTipAfeIgv('10')
            ->setTotalImpuestos((float) $item->igv)
            ->setMtoValorVenta((float) $item->line_base)
            ->setMtoPrecioUnitario((float) $item->unit_price_with_igv))
            ->all();

        return (new Invoice)
            ->setUblVersion('2.1')
            ->setTipoOperacion('0101')
            ->setTipoDoc($documentType)
            ->setSerie($storedInvoice->series)
            ->setCorrelativo((string) $storedInvoice->correlative)
            ->setFechaEmision(new DateTime($draft->issue_date->format('Y-m-d').' 12:00:00', new DateTimeZone('America/Lima')))
            ->setFormaPago(($draft->payment_method ?? 'contado') === 'credito'
                ? new FormaPagoCredito((float) $draft->outstanding_amount, $draft->currency)
                : new FormaPagoContado)
            ->setCuotas(array_map(fn (array $quota) => (new Cuota)
                ->setMoneda($draft->currency)->setMonto((float) $quota['amount'])
                ->setFechaPago(new DateTime($quota['due_date'].' 12:00:00', new DateTimeZone('America/Lima'))),
                $draft->installments ?? []))
            ->setTipoMoneda($draft->currency)
            ->setCompany($company)
            ->setClient($client)
            ->setMtoOperGravadas((float) $draft->subtotal)
            ->setMtoIGV((float) $draft->igv)
            ->setTotalImpuestos((float) $draft->igv)
            ->setValorVenta((float) $draft->subtotal)
            ->setSubTotal((float) $draft->total)
            ->setMtoImpVenta((float) $draft->total)
            ->setDetails($details)
            ->setLegends([
                (new Legend)
                    ->setCode('1000')
                    ->setValue($this->amountInWords->currency($draft->total, $draft->currency)),
            ]);
    }

    private function makeCreditNote(StoredCreditNote $storedNote, StoredCompany $storedCompany): Note
    {
        $draft = $storedNote->invoice->draft;
        $address = (new Address)
            ->setUbigueo($storedCompany->ubigeo)
            ->setDepartamento($storedCompany->department)
            ->setProvincia($storedCompany->province)
            ->setDistrito($storedCompany->district)
            ->setUrbanizacion('-')
            ->setDireccion($storedCompany->address)
            ->setCodLocal('0000');

        $company = (new Company)
            ->setRuc($storedCompany->ruc)
            ->setRazonSocial($storedCompany->legal_name)
            ->setNombreComercial($storedCompany->trade_name ?: $storedCompany->legal_name)
            ->setAddress($address);

        $client = $this->makeClient(
            $draft,
            (string) ($storedNote->invoice->document_type ?: '01'),
        );

        $details = $storedNote->items->map(fn ($item) => (new SaleDetail)
            ->setCodProducto('ITEM-'.str_pad((string) $item->position, 3, '0', STR_PAD_LEFT))
            // A line for an amount or for payment terms is not a product of the invoice.
            ->setUnidad($item->invoice_draft_item_id === null ? 'ZZ' : 'NIU')
            ->setCantidad((float) $item->quantity)
            ->setMtoValorUnitario((float) $item->unit_value)
            ->setDescripcion($item->description)
            ->setMtoBaseIgv((float) $item->line_base)
            ->setPorcentajeIgv(18.00)
            ->setIgv((float) $item->igv)
            ->setTipAfeIgv('10')
            ->setTotalImpuestos((float) $item->igv)
            ->setMtoValorVenta((float) $item->line_base)
            ->setMtoPrecioUnitario((float) $item->unit_price_with_igv))
            ->all();

        $note = (new Note)
            ->setUblVersion('2.1')
            ->setTipoDoc('07')
            ->setSerie($storedNote->series)
            ->setCorrelativo((string) $storedNote->correlative)
            ->setFechaEmision(new DateTime($storedNote->issue_date->format('Y-m-d').' 12:00:00', new DateTimeZone('America/Lima')))
            ->setTipDocAfectado((string) ($storedNote->invoice->document_type ?: '01'))
            ->setNumDocfectado($storedNote->invoice->number)
            ->setCodMotivo($storedNote->reason_code)
            ->setDesMotivo($storedNote->reason_description)
            ->setTipoMoneda($storedNote->currency)
            ->setCompany($company)
            ->setClient($client)
            ->setMtoOperGravadas((float) $storedNote->subtotal)
            ->setMtoIGV((float) $storedNote->igv)
            ->setTotalImpuestos((float) $storedNote->igv)
            ->setValorVenta((float) $storedNote->subtotal)
            ->setSubTotal((float) $storedNote->total)
            ->setMtoImpVenta((float) $storedNote->total)
            ->setDetails($details)
            ->setLegends([
                (new Legend)
                    ->setCode('1000')
                    ->setValue($this->amountInWords->currency($storedNote->total, $storedNote->currency)),
            ]);

        // Reason 13 replaces the credit terms of the invoice (SUNAT rules 3257, 3319 and 3320).
        if ($storedNote->reason_code === StoreCreditNoteRequest::PAYMENT_TERMS_REASON) {
            $note
                ->setFormaPago(new FormaPagoCredito((float) $storedNote->outstanding_amount, $storedNote->currency))
                ->setCuotas(array_map(fn (array $quota) => (new Cuota)
                    ->setMoneda($storedNote->currency)->setMonto((float) $quota['amount'])
                    ->setFechaPago(new DateTime($quota['due_date'].' 12:00:00', new DateTimeZone('America/Lima'))),
                    $storedNote->installments ?? []));
        }

        return $note;
    }

    private function makeClient(InvoiceDraft $draft, string $documentType): Client
    {
        $customerType = $this->boletaCustomerPolicy->customerType($draft);

        if ($documentType === '03' && $customerType === '0') {
            // Greenter's UBL template expects a Client object even when SUNAT
            // does not require buyer identification. Catalog 06 code 0 is the
            // no-document representation; '-' is an alphanumeric placeholder
            // allowed for this catalog entry and is never shown as a DNI.
            return (new Client)
                ->setTipoDoc('0')
                ->setNumDoc('-')
                ->setRznSocial('CLIENTE VARIOS');
        }

        return (new Client)
            ->setTipoDoc($customerType)
            ->setNumDoc($draft->customer_ruc)
            ->setRznSocial($draft->customer_name);
    }
}
