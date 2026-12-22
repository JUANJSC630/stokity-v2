<?php

namespace Tests\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A Factus API v2 for one NIT that remembers what it was sent, with the behaviours seen in the real sandbox
 * (answers and shapes recorded on 2026-12-10/12): 201 with number, CUFE and the DIAN QR; 422 when the totals do
 * not match to the peso or the DIAN refuses; 409 while another invoice of the NIT is pending; a repeated reference
 * answers 409 too; documents can be listed by reference, read by number and deleted until validated.
 *
 * Nothing leaves the test process: it installs itself with Http::fake().
 */
class FactusSimulator
{
    /** @var array<string, array<string, mixed>> reference => stored document */
    public array $bills = [];

    /** @var list<string> "METHOD /path" of every request, in order */
    public array $requests = [];

    /** Another integrator's invoice is pending on this NIT. */
    public bool $foreignPending = false;

    /** @var array{message: string, errors: array<string, string>}|null the DIAN refuses every invoice while set */
    public ?array $dianRejection = null;

    /** Factus is down (503) while set. */
    public bool $down = false;

    /** Factus validates the next invoice but the answer never reaches us. */
    public bool $dropNextAnswer = false;

    public bool $badCredentials = false;

    public string $companyName = 'FARMACIA PILOTO';

    /** Removing a refused document fails (503) while set. */
    public bool $failDeletes = false;

    /** @var list<array{number: string, email: string}> the e-mails Factus was asked to send */
    public array $emails = [];

    /** Factus refuses the address, as the sandbox does for addresses it does not know (422). */
    public bool $emailRejected = false;

    /** Factus cannot hand over the files of a document (503). */
    public bool $filesDown = false;

    /** @var array<string, array<string, mixed>> reference => stored credit note */
    public array $notes = [];

    /** @var array{message: string, errors: array<string, string>}|null the DIAN refuses every credit note while set */
    public ?array $noteRejection = null;

    private int $nextNote = 2114;

    private int $nextNumber = 990049710;

    public function __construct(public string $nit = '1113656855', public int $rangeId = 389, public int $creditRangeId = 1776) {}

    public function install(): static
    {
        Http::fake(fn (Request $request) => $this->handle($request));

        return $this;
    }

    /** @return list<array<string, mixed>> the payloads accepted so far */
    public function accepted(): array
    {
        return array_values(array_map(fn (array $bill) => $bill['payload'], array_filter($this->bills, fn (array $bill) => $bill['validated'])));
    }

    public function sent(string $needle): int
    {
        return count(array_filter($this->requests, fn (string $line) => str_contains($line, $needle)));
    }

    private function handle(Request $request): mixed
    {
        $path = parse_url($request->url(), PHP_URL_PATH);
        $this->requests[] = $request->method().' '.$path;

        if ($path === '/oauth/token') {
            return $this->badCredentials
                ? Http::response(['error' => 'invalid_grant', 'message' => 'The user credentials were incorrect.'], 400)
                : Http::response(['token_type' => 'Bearer', 'expires_in' => 3600, 'access_token' => 'sim-'.bin2hex(random_bytes(8)), 'refresh_token' => 'r']);
        }

        if ($this->down) {
            return Http::response(['status' => 'Service Unavailable', 'message' => 'Servicio no disponible'], 503);
        }

        return match (true) {
            $path === '/v2/companies' => Http::response(['status' => 'OK', 'data' => ['nit' => $this->nit, 'dv' => (string) self::dv($this->nit), 'graphic_representation_name' => $this->companyName]]),
            $path === '/v2/subscriptions' => Http::response(['status' => 'OK', 'data' => [
                ['name' => 'Facturación y Nómina', 'supported_document_types' => ['Factura de Venta', 'Nota Crédito'], 'documents_quota' => 150, 'documents_consumed' => 12, 'documents_available' => 138, 'expires_at' => '2027-12-22T00:00:00Z', 'has_expired' => false, 'is_active' => true, 'has_unlimited_quota' => false],
                ['name' => 'Recepción de documentos', 'supported_document_types' => ['Documento recibido'], 'documents_available' => 9999, 'expires_at' => '2027-12-22T00:00:00Z', 'is_active' => true],
            ]]),
            $path === '/v2/numbering-ranges' => $this->ranges((string) ($request->data()['filter']['document'] ?? '21')),
            $path === '/v2/bills/validate' && $request->method() === 'POST' => $this->validateBill($request->data()),
            preg_match('#^/v2/(bills|credit-notes)/([^/]+)/(download-pdf|download-attached-document-xml|send-email)$#', $path, $file) === 1 => $this->file($file[1], rawurldecode($file[2]), $file[3], $request->data()),
            $path === '/v2/credit-notes/validate' && $request->method() === 'POST' => $this->validateNote($request->data()),
            $path === '/v2/credit-notes' && $request->method() === 'GET' => $this->listNotes((string) ($request->data()['filter']['reference_code'] ?? '')),
            $request->method() === 'DELETE' && str_starts_with($path, '/v2/credit-notes/reference/') => $this->deleteNote(rawurldecode(substr($path, strlen('/v2/credit-notes/reference/')))),
            $request->method() === 'GET' && str_starts_with($path, '/v2/credit-notes/') => $this->showNote(rawurldecode(substr($path, strlen('/v2/credit-notes/')))),
            $path === '/v2/bills' && $request->method() === 'GET' => $this->listBills((string) ($request->data()['filter']['reference_code'] ?? '')),
            $request->method() === 'DELETE' && str_starts_with($path, '/v2/bills/destroy/reference/') => $this->deleteBill(rawurldecode(substr($path, strlen('/v2/bills/destroy/reference/')))),
            $request->method() === 'GET' && str_starts_with($path, '/v2/bills/') => $this->showBill(rawurldecode(substr($path, strlen('/v2/bills/')))),
            default => Http::response(['status' => 'Not Found', 'message' => 'Recurso no encontrado'], 404),
        };
    }

    /** @param  array<string, mixed>  $payload */
    private function validateBill(array $payload): mixed
    {
        if ($this->foreignPending) {
            return Http::response(['status' => 'Conflict', 'message' => 'Se encontró una factura pendiente por enviar a la DIAN'], 409);
        }

        // Seen on the real sandbox: a repeated reference answers 201 with the document already issued, not a conflict.
        $reference = (string) ($payload['reference_code'] ?? '');
        if (isset($this->bills[$reference])) {
            return Http::response(['status' => 'Created', 'message' => "Documento con el código de referencia {$reference} registrado y validado con éxito", 'data' => $this->view($reference)], 201);
        }

        if ((int) ($payload['numbering_range_id'] ?? 0) !== $this->rangeId) {
            return Http::response(['status' => 'Unprocessable Entity', 'message' => 'Error de validación', 'errors' => ['numbering_range_id' => ['El rango de numeración seleccionado no es válido.']]], 422);
        }

        if (blank($payload['customer']['identification'] ?? null) || blank($payload['items'] ?? [])) {
            return Http::response(['status' => 'Unprocessable Entity', 'message' => 'Error de validación', 'errors' => ['customer.identification' => ['El campo es obligatorio.']]], 422);
        }

        $total = self::totalOf($payload);
        $paid = array_sum(array_map(fn (array $payment) => (float) $payment['amount'], $payload['payment_details'] ?? []));
        if (abs($total - $paid) >= 1) {
            return Http::response(['status' => 'Unprocessable Entity', 'message' => 'La suma de los pagos no coincide con el total de la factura. Total esperado: '.number_format($total, 2, '.', '')], 422);
        }

        if ($this->dianRejection !== null) {
            return Http::response(['status' => 'Unprocessable Entity', 'message' => $this->dianRejection['message'], 'data' => ['errors' => $this->dianRejection['errors']]], 422);
        }

        $number = 'SETP'.$this->nextNumber++;
        $cufe = hash('sha384', $reference.$number);
        $this->bills[$reference] = ['number' => $number, 'cufe' => $cufe, 'validated' => true, 'payload' => $payload];

        if ($this->dropNextAnswer) {
            $this->dropNextAnswer = false;

            throw new ConnectionException('cURL error 28: Operation timed out');
        }

        return Http::response(['status' => 'Created', 'message' => "Documento con el código de referencia {$reference} registrado y validado con éxito", 'data' => $this->view($reference)], 201);
    }

    /** @param  array<string, mixed>  $payload */
    private function validateNote(array $payload): mixed
    {
        $conflict = ['status' => 'Conflict', 'message' => 'Se encontró una factura pendiente por enviar a la DIAN'];
        $invalid = fn (string $field, string $message) => Http::response(['status' => 'Unprocessable Entity', 'message' => 'Error de validación', 'errors' => [$field => [$message]]], 422);

        $reference = (string) ($payload['reference_code'] ?? '');
        if ($this->foreignPending) {
            return Http::response($conflict, 409);
        }
        if (isset($this->notes[$reference])) {
            return Http::response(['status' => 'Created', 'message' => "Documento con el código de referencia {$reference} registrado y validado con éxito", 'data' => $this->noteView($reference)], 201);
        }
        if ((int) ($payload['numbering_range_id'] ?? 0) !== $this->creditRangeId) {
            return $invalid('numbering_range_id', 'El rango de numeración seleccionado no es válido.');
        }

        $billReference = collect($this->bills)->search(fn (array $bill) => $bill['number'] === ($payload['bill_number'] ?? null));
        if ($billReference === false || ! $this->bills[$billReference]['validated']) {
            return $invalid('bill_number', 'La factura referenciada no existe o no está validada.');
        }
        if (! in_array((string) ($payload['correction_concept_code'] ?? ''), ['1', '2'], true)) {
            return $invalid('correction_concept_code', 'El concepto de corrección no es válido.');
        }

        $total = self::totalOf($payload);
        $paid = array_sum(array_map(fn (array $payment) => (float) $payment['amount'], $payload['payment_details'] ?? []));
        if (abs($total - $paid) >= 1) {
            return Http::response(['status' => 'Unprocessable Entity', 'message' => 'La suma de los pagos no coincide con el total de la nota. Total esperado: '.number_format($total, 2, '.', '')], 422);
        }

        $billTotal = self::totalOf($this->bills[$billReference]['payload']);
        $credited = collect($this->notes)->where('bill_number', $payload['bill_number'])->sum('total');
        if ($credited + $total > $billTotal + 1) {
            return Http::response(['status' => 'Unprocessable Entity', 'message' => 'La nota crédito supera el valor de la factura.'], 422);
        }
        if ((string) $payload['correction_concept_code'] === '2' && ($credited > 0 || abs($total - $billTotal) >= 1)) {
            return Http::response(['status' => 'Unprocessable Entity', 'message' => 'La anulación debe acreditar el total de la factura.'], 422);
        }

        if ($this->noteRejection !== null) {
            return Http::response(['status' => 'Unprocessable Entity', 'message' => $this->noteRejection['message'], 'data' => ['errors' => $this->noteRejection['errors']]], 422);
        }

        $number = 'CRTE'.$this->nextNote++;
        $cude = hash('sha384', $reference.$number);
        $this->notes[$reference] = ['number' => $number, 'cude' => $cude, 'validated' => true, 'bill_number' => $payload['bill_number'], 'concept' => (string) $payload['correction_concept_code'], 'total' => $total, 'payload' => $payload];

        if ($this->dropNextAnswer) {
            $this->dropNextAnswer = false;

            throw new ConnectionException('cURL error 28: Operation timed out');
        }

        return Http::response(['status' => 'Created', 'message' => "Documento con el código de referencia {$reference} registrado y validado con éxito", 'data' => $this->noteView($reference)], 201);
    }

    private function listNotes(string $reference): mixed
    {
        $found = isset($this->notes[$reference]) ? [['number' => $this->notes[$reference]['number'], 'reference_code' => $reference]] : [];

        return Http::response(['status' => 'OK', 'data' => ['data' => $found, 'pagination' => ['total' => count($found)]]]);
    }

    private function showNote(string $number): mixed
    {
        foreach (array_keys($this->notes) as $reference) {
            if ($this->notes[$reference]['number'] === $number) {
                return Http::response(['status' => 'OK', 'message' => 'Solicitud exitosa', 'data' => $this->noteView($reference)]);
            }
        }

        return Http::response(['status' => 'Not Found', 'message' => 'Nota crédito no encontrada'], 404);
    }

    private function deleteNote(string $reference): mixed
    {
        if (! isset($this->notes[$reference])) {
            return Http::response(['status' => 'Not Found', 'message' => "No existe un documento con código de referencia {$reference}"], 404);
        }
        if ($this->notes[$reference]['validated']) {
            return Http::response(['status' => 'Conflict', 'message' => "Documento con código de referencia {$reference} se encuentra validado"], 409);
        }
        unset($this->notes[$reference]);

        return Http::response(['status' => 'OK', 'message' => 'Documento eliminado']);
    }

    /** @return array<string, mixed> */
    private function noteView(string $reference): array
    {
        $note = $this->notes[$reference];

        return [
            'reference_code' => $reference,
            'number' => $note['number'],
            'is_validated' => $note['validated'],
            'validated_at' => now()->format('d-m-Y h:i:s A'),
            'cude' => $note['cude'],
            'links' => ['qr' => 'https://catalogo-vpfe-hab.dian.gov.co/document/searchqr?documentkey='.$note['cude'], 'public_url' => 'https://app-sandbox.factus.com.co/documents/credit-notes/'.substr($note['cude'], 0, 40)],
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function file(string $collection, string $number, string $what, array $data): mixed
    {
        $exists = collect($collection === 'bills' ? $this->bills : $this->notes)->contains(fn (array $document) => $document['number'] === $number);
        if (! $exists) {
            return Http::response(['status' => 'Not Found', 'message' => 'Documento no encontrado'], 404);
        }
        if ($this->filesDown) {
            return Http::response(['status' => 'Service Unavailable', 'message' => 'Servicio no disponible'], 503);
        }

        if ($what === 'send-email') {
            if ($this->emailRejected) {
                return Http::response(['status' => 'Validation error', 'message' => 'Error de validación', 'data' => ['message' => 'Error de validación', 'errors' => ['email' => ['El correo no esta autorizado para recibir correos en el entorno sandbox']]]], 422);
            }
            $this->emails[] = ['number' => $number, 'email' => (string) ($data['email'] ?? '')];

            return Http::response(['status' => 'OK', 'message' => 'Correo enviado']);
        }

        return $what === 'download-pdf'
            ? Http::response(['status' => 'OK', 'data' => ['file_name' => 'fv'.$number, 'pdf_base_64_encoded' => base64_encode(self::pdfOf($number))]])
            : Http::response(['status' => 'OK', 'data' => ['file_name' => 'fv'.$number, 'xml_base_64_encoded' => base64_encode(self::xmlOf($number))]]);
    }

    public static function pdfOf(string $number): string
    {
        return "%PDF-1.4\n% documento {$number}\n%%EOF";
    }

    public static function xmlOf(string $number): string
    {
        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?><AttachedDocument><Number>{$number}</Number></AttachedDocument>";
    }

    private function ranges(string $document): mixed
    {
        $range = $document === '22'
            ? ['id' => $this->creditRangeId, 'document' => 'Nota Crédito', 'prefix' => 'NC', 'from' => 1, 'to' => 5000, 'current' => 1, 'end_date' => '2030-01-19', 'is_expired' => false, 'is_active' => 1]
            : ['id' => $this->rangeId, 'document' => 'Factura de Venta', 'prefix' => 'SETP', 'from' => 990000000, 'to' => 995000000, 'current' => 990049711, 'end_date' => '2030-01-19', 'is_expired' => false, 'is_active' => 1];

        return Http::response(['status' => 'OK', 'data' => ['data' => [$range], 'pagination' => ['total' => 1]]]);
    }

    private function listBills(string $reference): mixed
    {
        $found = isset($this->bills[$reference]) ? [['number' => $this->bills[$reference]['number'], 'reference_code' => $reference]] : [];

        return Http::response(['status' => 'OK', 'data' => ['data' => $found, 'pagination' => ['total' => count($found)]]]);
    }

    private function showBill(string $number): mixed
    {
        foreach (array_keys($this->bills) as $reference) {
            if ($this->bills[$reference]['number'] === $number) {
                return Http::response(['status' => 'OK', 'message' => 'Solicitud exitosa', 'data' => $this->view($reference)]);
            }
        }

        return Http::response(['status' => 'Not Found', 'message' => 'Factura no encontrada'], 404);
    }

    private function deleteBill(string $reference): mixed
    {
        if ($this->failDeletes) {
            return Http::response(['status' => 'Service Unavailable', 'message' => 'Servicio no disponible'], 503);
        }
        if (! isset($this->bills[$reference])) {
            return Http::response(['status' => 'Not Found', 'message' => "No existe un documento con código de referencia {$reference}"], 404);
        }
        if ($this->bills[$reference]['validated']) {
            return Http::response(['status' => 'Conflict', 'message' => "Documento con código de referencia {$reference} se encuentra validado"], 409);
        }
        unset($this->bills[$reference]);

        return Http::response(['status' => 'OK', 'message' => 'Documento eliminado']);
    }

    /** @return array<string, mixed> */
    private function view(string $reference): array
    {
        $bill = $this->bills[$reference];

        return [
            'reference_code' => $reference,
            'number' => $bill['number'],
            'is_validated' => $bill['validated'],
            'validated_at' => now()->format('d-m-Y h:i:s A'),
            'cufe' => $bill['cufe'],
            'company' => ['nit' => $this->nit, 'dv' => (string) self::dv($this->nit)],
            'links' => [
                'qr' => 'https://catalogo-vpfe-hab.dian.gov.co/document/searchqr?documentkey='.$bill['cufe'],
                'public_url' => 'https://app-sandbox.factus.com.co/documents/bills/'.substr($bill['cufe'], 0, 40),
            ],
        ];
    }

    /** What Factus charges: each line's tax rounded to the cent, plus the cash rounding. @param array<string, mixed> $payload */
    public static function totalOf(array $payload): float
    {
        $cents = (int) round((float) ($payload['cash_rounding_amount'] ?? 0) * 100);
        foreach ($payload['items'] ?? [] as $item) {
            $base = (int) round((float) $item['price'] * 100) * (int) $item['quantity'] - (int) round((float) ($item['discount_amount'] ?? 0) * 100);
            $rate = (int) ($item['taxes'][0]['rate'] ?? 0);
            $cents += $base + intdiv($base * $rate + 50, 100);
        }

        return $cents / 100;
    }

    /** DIAN check digit of a NIT. */
    public static function dv(string $nit): int
    {
        $primes = [3, 7, 13, 17, 19, 23, 29, 37, 41, 43, 47, 53, 59, 67, 71];
        $sum = 0;
        foreach (array_reverse(str_split($nit)) as $index => $digit) {
            $sum += (int) $digit * $primes[$index];
        }
        $rest = $sum % 11;

        return $rest > 1 ? 11 - $rest : $rest;
    }
}
