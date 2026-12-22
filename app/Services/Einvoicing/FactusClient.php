<?php

namespace App\Services\Einvoicing;

use App\Models\EinvoicingAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/**
 * Factus API v2 for one tenant's account. Tokens last an hour: they are
 * cached encrypted and requested again when Factus answers 401.
 */
class FactusClient
{
    public function __construct(private EinvoicingAccount $account)
    {
        if (! $account->hasCredentials()) {
            throw new EinvoicingException('El negocio no tiene credenciales de Factus.');
        }
    }

    /** @return array<string, mixed> */
    public function company(): array
    {
        return $this->send('get', '/v2/companies')->json('data') ?? [];
    }

    /**
     * The packages of documents the NIT has bought: what is left and until when.
     *
     * @return list<array<string, mixed>>
     */
    public function subscriptions(): array
    {
        return $this->send('get', '/v2/subscriptions')->json('data') ?? [];
    }

    /**
     * Active numbering ranges of a DIAN document type: 21 invoices, 22 credit notes.
     *
     * @return list<array<string, mixed>>
     */
    public function numberingRanges(int $documentCode): array
    {
        return $this->send('get', '/v2/numbering-ranges', ['filter' => ['document' => $documentCode, 'is_active' => 1]])->json('data.data') ?? [];
    }

    public function validateBill(array $payload): Response
    {
        return $this->send('post', '/v2/bills/validate', $payload);
    }

    public function validateCreditNote(array $payload): Response
    {
        return $this->send('post', '/v2/credit-notes/validate', $payload);
    }

    /**
     * The invoice Factus holds under our reference code, if it holds one: how a 409 or a lost answer is settled.
     *
     * @return array<string, mixed>|null
     */
    public function findBillByReference(string $referenceCode): ?array
    {
        $found = $this->send('get', '/v2/bills', ['filter' => ['reference_code' => $referenceCode]]);

        foreach ($found->json('data.data') ?? [] as $bill) {
            if (($bill['reference_code'] ?? null) === $referenceCode) {
                return $bill;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findCreditNoteByReference(string $referenceCode): ?array
    {
        $found = $this->send('get', '/v2/credit-notes', ['filter' => ['reference_code' => $referenceCode]]);

        foreach ($found->json('data.data') ?? [] as $note) {
            if (($note['reference_code'] ?? null) === $referenceCode) {
                return $note;
            }
        }

        return null;
    }

    public function creditNote(string $number): Response
    {
        return $this->send('get', '/v2/credit-notes/'.rawurlencode($number));
    }

    public function bill(string $number): Response
    {
        return $this->send('get', '/v2/bills/'.rawurlencode($number));
    }

    /** Removes a document the DIAN did not validate, so it stops blocking the NIT. */
    public function deleteBill(string $referenceCode): Response
    {
        return $this->send('delete', '/v2/bills/destroy/reference/'.rawurlencode($referenceCode));
    }

    public function deleteCreditNote(string $referenceCode): Response
    {
        return $this->send('delete', '/v2/credit-notes/reference/'.rawurlencode($referenceCode));
    }

    /** The signed XML with the DIAN answer attached (AttachedDocument): the one a customer is given. */
    public function billXml(string $number): Response
    {
        return $this->send('get', '/v2/bills/'.rawurlencode($number).'/download-attached-document-xml');
    }

    public function creditNoteXml(string $number): Response
    {
        return $this->send('get', '/v2/credit-notes/'.rawurlencode($number).'/download-attached-document-xml');
    }

    /** Factus sends its own e-mail with the link to the document and the PDF and XML attached. */
    public function sendBillEmail(string $number, string $email): Response
    {
        return $this->send('post', '/v2/bills/'.rawurlencode($number).'/send-email', ['email' => $email]);
    }

    public function sendCreditNoteEmail(string $number, string $email): Response
    {
        return $this->send('post', '/v2/credit-notes/'.rawurlencode($number).'/send-email', ['email' => $email]);
    }

    public function billPdf(string $number): Response
    {
        return $this->send('get', '/v2/bills/'.rawurlencode($number).'/download-pdf');
    }

    public function creditNotePdf(string $number): Response
    {
        return $this->send('get', '/v2/credit-notes/'.rawurlencode($number).'/download-pdf');
    }

    /**
     * @param  'get'|'post'|'delete'  $method
     *
     * @throws EinvoicingException when Factus cannot be reached
     */
    private function send(string $method, string $path, array $data = []): Response
    {
        $response = $this->call($method, $path, $data, $this->token());

        if ($response->status() === 401) {
            $this->forgetToken();
            $response = $this->call($method, $path, $data, $this->token());
        }

        return $response;
    }

    private function call(string $method, string $path, array $data, string $token): Response
    {
        try {
            return $this->http()->withToken($token)->{$method}($path, $data);
        } catch (ConnectionException) {
            throw new EinvoicingException('No hubo respuesta de Factus. Se reintentará.', retryable: true);
        }
    }

    private function token(): string
    {
        $cached = Cache::get($this->cacheKey());
        if (is_string($cached)) {
            return Crypt::decryptString($cached);
        }

        try {
            $response = $this->http()->asForm()->post('/oauth/token', [
                'grant_type' => 'password',
                'client_id' => $this->account->client_id,
                'client_secret' => $this->account->client_secret,
                'username' => $this->account->username,
                'password' => $this->account->password,
            ]);
        } catch (ConnectionException) {
            throw new EinvoicingException('No hubo respuesta de Factus. Se reintentará.', retryable: true);
        }

        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token)) {
            throw new EinvoicingException(
                $response->serverError()
                    ? 'Factus no está respondiendo. Se reintentará.'
                    : 'Factus rechazó las credenciales del negocio. Revísalas en el panel de administración.',
                retryable: $response->serverError(),
            );
        }

        $seconds = max(60, (int) $response->json('expires_in', 3600) - 120);
        Cache::put($this->cacheKey(), Crypt::encryptString($token), $seconds);

        return $token;
    }

    private function forgetToken(): void
    {
        Cache::forget($this->cacheKey());
    }

    /** Changes with the environment or the credentials, so a stale token is never reused. */
    private function cacheKey(): string
    {
        return 'factus-token:'.$this->account->tenant_id.':'.hash('sha256', implode('|', [
            $this->account->environment,
            $this->account->client_id,
            $this->account->username,
            $this->account->password,
        ]));
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl((string) config('services.factus.urls.'.$this->account->environment))
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout((int) config('services.factus.timeout', 45));
    }
}
