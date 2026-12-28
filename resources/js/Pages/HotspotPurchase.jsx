import { Head } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import './hotspot-purchase.css';

const priceFormat = new Intl.NumberFormat('id-ID');
const durationUnits = { m: 'menit', h: 'jam', d: 'hari', w: 'minggu' };

function formatPrice(price) {
    return `Rp ${priceFormat.format(Math.round(Number(price || 0)))}`;
}

function packageDuration(profile) {
    const duration = profile.session_duration;
    if (!duration) return `${profile.validity_days} ${profile.validity_unit === 'hours' ? 'jam' : 'hari'}`;

    const parts = /^(\d+)([mhdw])$/i.exec(duration);
    return parts ? `${parts[1]} ${durationUnits[parts[2].toLowerCase()]}` : duration;
}

async function hotspotRequest(apiUrl, action, options) {
    const response = await fetch(`${apiUrl}?action=${action}`, options).catch(error => {
        if (error.name === 'AbortError') throw error;
        throw new Error('Koneksi ke server terputus. Periksa koneksi Anda.');
    });
    const payload = await response.json().catch(() => ({ message: 'Respons server tidak dapat dibaca.' }));
    if (!response.ok || !(payload.ok ?? payload.success)) {
        throw new Error(payload.message || 'Permintaan gagal.');
    }
    return payload.data;
}

function ProfileCard({ profile, selected, disabled, onSelect }) {
    return (
        <button type="button" className="beli-pkg" aria-pressed={selected} disabled={disabled} onClick={onSelect}>
            <span className="beli-pkg-heading">
                <span className="beli-duration">{packageDuration(profile)}</span>
                <span className="beli-selection" aria-hidden="true" />
            </span>
            <strong className="beli-pkg-name">{profile.name}</strong>
            <span className="beli-price">{formatPrice(profile.price)}</span>
            {profile.description && <span className="beli-description">{profile.description}</span>}
            <span className="beli-pkg-facts">
                {profile.mikrotik_rate_limit && <span>Rate {profile.mikrotik_rate_limit}</span>}
                <span>{Number(profile.shared_users || 1)} perangkat</span>
            </span>
        </button>
    );
}

function VoucherResult({ voucher, onReset }) {
    const [copyStatus, setCopyStatus] = useState('');
    const codeField = useRef(null);
    const heading = useRef(null);

    useEffect(() => { heading.current.focus(); }, []);

    async function copyCode() {
        try {
            await navigator.clipboard.writeText(voucher.code);
            setCopyStatus('Kode voucher tersalin.');
        } catch {
            codeField.current.focus();
            codeField.current.select();
            setCopyStatus('Salin kode yang dipilih.');
        }
    }

    return (
        <div id="beliResult" className="beli-issued">
            <h2 tabIndex={-1} ref={heading}>Voucher aktif</h2>
            <p>{voucher.package_name} · {voucher.duration_label}</p>
            <label htmlFor="beliCode">Kode voucher</label>
            <input ref={codeField} readOnly id="beliCode" className="beli-issued-code mono" value={voucher.code} />
            <button className="btn beli-primary" type="button" onClick={copyCode}>Salin kode</button>
            <p className="beli-copy-status" role="status">{copyStatus}</p>
            {voucher.dns_name && <p className="beli-login-address">Alamat login WiFi <span className="mono">http://{voucher.dns_name}</span></p>}
            <button className="btn beli-secondary" type="button" onClick={onReset}>Beli voucher lagi</button>
        </div>
    );
}

export default function HotspotPurchase({ ispName, basePath }) {
    const apiUrl = `${basePath}/api.php`;
    const [catalogVersion, setCatalogVersion] = useState(0);
    const [profiles, setProfiles] = useState(null);
    const [catalogError, setCatalogError] = useState('');
    const [selectedId, setSelectedId] = useState(null);
    const [processing, setProcessing] = useState(false);
    const [voucher, setVoucher] = useState(null);
    const [purchaseError, setPurchaseError] = useState('');
    const purchasing = useRef(false);
    const selected = profiles?.find(profile => profile.id === selectedId) ?? profiles?.[0];

    useEffect(() => {
        const request = new AbortController();
        setProfiles(null);
        setCatalogError('');
        hotspotRequest(apiUrl, 'hotspot_portal_catalog', { signal: request.signal })
            .then(data => setProfiles(data.profiles ?? []))
            .catch(error => {
                if (!request.signal.aborted) setCatalogError(error.message);
            });
        return () => request.abort();
    }, [apiUrl, catalogVersion]);

    async function purchase(event) {
        event.preventDefault();
        if (!selected || purchasing.current || voucher) return;

        const phone = new FormData(event.currentTarget).get('phone').trim();
        purchasing.current = true;
        setProcessing(true);
        setPurchaseError('');
        try {
            const issued = await hotspotRequest(apiUrl, 'hotspot_portal_buy', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ package_id: selected.id, phone }),
            });
            setVoucher(issued);
        } catch (error) {
            setPurchaseError(error.message);
        } finally {
            purchasing.current = false;
            setProcessing(false);
        }
    }

    return (
        <>
            <Head title={`Beli Voucher WiFi — ${ispName}`} />
            <main className="beli-wrap">
                <header className="beli-header">
                    <div className="beli-header-top">
                        <span className="beli-brand">{ispName}</span>
                        <a className="beli-portal-link" href={`${basePath}/portal.php`}>Portal pelanggan <span aria-hidden="true">↗</span></a>
                    </div>
                    <h1>Voucher WiFi</h1>
                    <p>Pilih paket yang cocok. Gunakan kode voucher untuk masuk ke hotspot setelah pembelian.</p>
                </header>

                <div id="beliContent" className="beli-content">
                    <section aria-labelledby="beliCatalogTitle">
                        <h2 id="beliCatalogTitle">Pilih paket</h2>
                        {catalogError && (
                            <div className="beli-catalog-state" role="alert">
                                <strong>Katalog gagal dimuat</strong>
                                <p>{catalogError}</p>
                                <button className="btn beli-secondary" type="button" onClick={() => setCatalogVersion(version => version + 1)}>Coba lagi</button>
                            </div>
                        )}
                        {!profiles && !catalogError && <div className="beli-catalog-state" role="status">Memuat paket voucher…</div>}
                        {profiles?.length === 0 && <div className="beli-catalog-state">Belum ada paket yang tersedia untuk pembelian mandiri.</div>}

                        {selected && (
                            <div className="beli-grid">
                                {profiles.map(profile => <ProfileCard key={profile.id} profile={profile} selected={profile.id === selected.id}
                                    disabled={processing || Boolean(voucher)} onSelect={() => {
                                        setSelectedId(profile.id);
                                        setPurchaseError('');
                                    }} />)}
                            </div>
                        )}
                    </section>

                    {selected && (
                        <section className="beli-checkout" aria-label="Ringkasan pembelian">
                            {voucher ? <VoucherResult voucher={voucher} onReset={() => setVoucher(null)} /> : (
                                <form id="beliForm" onSubmit={purchase} aria-busy={processing}>
                                    <h2>Ringkasan pembelian</h2>
                                    <div className="beli-order-line">
                                        <strong>{selected.name}</strong>
                                        <span>{packageDuration(selected)} · {Number(selected.shared_users || 1)} perangkat</span>
                                    </div>
                                    <label htmlFor="beliPhone">Nomor WhatsApp <span>(opsional)</span></label>
                                    <input id="beliPhone" name="phone" className="input" type="tel" autoComplete="tel"
                                        inputMode="tel" placeholder="0812xxxxxxxx" />
                                    <div className="beli-total"><span>Total</span><strong>{formatPrice(selected.price)}</strong></div>
                                    {purchaseError && <p className="beli-error" role="alert">{purchaseError}</p>}
                                    <button type="submit" id="beliBtn" className="btn beli-primary" disabled={processing}>
                                        {processing ? 'Memproses voucher…' : 'Beli dan aktifkan voucher'}
                                    </button>
                                </form>
                            )}
                        </section>
                    )}
                </div>
            </main>
        </>
    );
}
