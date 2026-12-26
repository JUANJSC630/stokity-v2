<?php

namespace App\Http\Controllers;

use App\Models\EinvoicingAccount;
use App\Models\ElectronicDocument;
use App\Services\Einvoicing\EinvoicingException;
use App\Services\Einvoicing\FactusClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * What a business gives its customer of a validated electronic invoice or credit note: the PDF, the XML and an e-mail
 * with both. Factus holds the files; they are asked for on the spot and never kept here.
 */
class ElectronicDocumentFileController extends Controller
{
    public function pdf(ElectronicDocument $document): Response|RedirectResponse
    {
        return $this->download($document, 'pdf');
    }

    public function xml(ElectronicDocument $document): Response|RedirectResponse
    {
        return $this->download($document, 'xml');
    }

    public function email(Request $request, ElectronicDocument $document): RedirectResponse
    {
        $this->authorizeFor($document);
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:255']], [
            'email.required' => 'Escribe el correo al que se envía.',
            'email.email' => 'El correo no es válido.',
        ]);

        if (! $document->isValidated()) {
            return back()->with('error', 'Solo se envía por correo un documento que la DIAN ya validó.');
        }

        try {
            $client = $this->client();
            $response = $document->kind === ElectronicDocument::KIND_BILL
                ? $client->sendBillEmail((string) $document->number, $data['email'])
                : $client->sendCreditNoteEmail((string) $document->number, $data['email']);
        } catch (EinvoicingException $e) {
            throw ValidationException::withMessages(['email' => $e->getMessage()]);
        }

        if (! $response->successful()) {
            Log::warning('Factus did not send an electronic document by e-mail', ['document' => $document->id, 'status' => $response->status()]);

            throw ValidationException::withMessages(['email' => $this->reasonOf($response) ?: 'Factus no pudo enviar el correo. Inténtalo de nuevo.']);
        }

        return back()->with('success', "Enviamos {$document->number} a {$data['email']}.");
    }

    /**
     * What Factus says went wrong, in its own words: the first message of its validation errors (that is where it puts
     * "the address is not allowed in the sandbox") or, failing that, its general message.
     */
    private function reasonOf(\Illuminate\Http\Client\Response $response): string
    {
        foreach ((array) $response->json('data.errors', []) as $messages) {
            $first = is_array($messages) ? ($messages[0] ?? null) : $messages;
            if (is_string($first) && $first !== '') {
                return $first;
            }
        }

        return (string) $response->json('message', '');
    }

    private function download(ElectronicDocument $document, string $format): Response|RedirectResponse
    {
        $this->authorizeFor($document);

        if (! $document->isValidated()) {
            return back()->with('error', 'Solo se descarga un documento que la DIAN ya validó.');
        }

        try {
            $client = $this->client();
            $isBill = $document->kind === ElectronicDocument::KIND_BILL;
            $number = (string) $document->number;
            $response = match (true) {
                $format === 'pdf' && $isBill => $client->billPdf($number),
                $format === 'pdf' => $client->creditNotePdf($number),
                $isBill => $client->billXml($number),
                default => $client->creditNoteXml($number),
            };
        } catch (EinvoicingException $e) {
            return back()->with('error', $e->getMessage());
        }

        $encoded = $response->json($format === 'pdf' ? 'data.pdf_base_64_encoded' : 'data.xml_base_64_encoded');
        $bytes = is_string($encoded) ? base64_decode($encoded, true) : false;
        if (! $response->successful() || $bytes === false || $bytes === '') {
            Log::warning('Factus did not return an electronic document file', ['document' => $document->id, 'format' => $format, 'status' => $response->status()]);

            return back()->with('error', 'Factus no pudo entregar el archivo ahora. Inténtalo de nuevo en unos minutos.');
        }

        $name = preg_replace('/[^A-Za-z0-9_-]/', '', $number).'.'.$format;

        return response($bytes, 200, [
            'Content-Type' => $format === 'pdf' ? 'application/pdf' : 'application/xml',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Whoever sees the invoice on the sale may take its files: the issuers and the readers of the list, in their branch. */
    private function authorizeFor(ElectronicDocument $document): void
    {
        $user = Auth::user();
        abort_unless($user->can('einvoicing.view') || $user->can('einvoicing.issue'), 403);
        abort_if($user->isRestrictedToOwnBranch() && ($user->branch_id === null || $document->sale?->branch_id !== $user->branch_id), 403, 'No tienes acceso a esta venta.');
    }

    private function client(): FactusClient
    {
        $account = EinvoicingAccount::query()->first();
        if ($account === null || ! $account->hasCredentials()) {
            throw new EinvoicingException('La facturación electrónica del negocio no está configurada.');
        }

        return new FactusClient($account);
    }
}
