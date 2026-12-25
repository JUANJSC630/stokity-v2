import QRCode from 'react-qr-code';

export interface ElectronicTicketDocument {
    number: string | null;
    document_key: string | null;
    qr_url: string | null;
    /** Who it was made out to, when it is not simply the client of the sale. */
    buyer?: { name: string; identification: string } | null;
}

/**
 * What a validated electronic invoice (or credit note) adds to a ticket: what it is, its number, the NIT of the issuer,
 * the CUFE/CUDE and the DIAN QR to check it. Rendered only for a document the DIAN has validated.
 */
export function ElectronicDocumentBlock({
    title,
    keyLabel,
    document,
    nit,
}: {
    title: string;
    keyLabel: 'CUFE' | 'CUDE';
    document: ElectronicTicketDocument;
    nit?: string | null;
}) {
    const mono = { fontFamily: "'Courier New', Courier, monospace", fontSize: '12px' } as const;

    return (
        <div data-testid="electronic-document" style={{ ...mono, textAlign: 'center', margin: '6px 0' }}>
            <div style={{ fontWeight: 'bold' }}>{title}</div>
            <div>No. {document.number}</div>
            {nit && <div>NIT {nit}</div>}
            <div>Validada por la DIAN</div>
            <div style={{ textAlign: 'left', marginTop: 4, fontWeight: 'bold' }}>{keyLabel}:</div>
            <div style={{ textAlign: 'left', fontSize: '9px', wordBreak: 'break-all' }}>{document.document_key}</div>
            {document.qr_url && (
                <div style={{ display: 'flex', justifyContent: 'center', marginTop: 4 }}>
                    <QRCode size={96} value={document.qr_url} viewBox="0 0 256 256" />
                </div>
            )}
        </div>
    );
}
