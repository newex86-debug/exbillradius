import { Link } from '@inertiajs/react';
import { useRef, useState } from 'react';

export default function LoginScreen({ authBrand, basePath, status, hidden = false, onLogin, tenantSlug = 'default', ispName = 'VizBill', isLandlord = true }) {
    const inTenantWorkspace = !isLandlord && tenantSlug && tenantSlug !== 'default';
    const [username, setUsername] = useState('');
    const [password, setPassword] = useState('');
    const [passwordVisible, setPasswordVisible] = useState(false);
    const [pending, setPending] = useState(false);
    const [error, setError] = useState('');
    const submitting = useRef(false);

    async function submit(event) {
        event.preventDefault();
        if (status !== 'ready' || submitting.current) return;

        submitting.current = true;
        setPending(true);
        setError('');
        try {
            // Read the DOM values so password-manager autofill also works.
            const fields = new FormData(event.currentTarget);
            await onLogin({ username: fields.get('username').trim(), password: fields.get('password') });
            setPassword('');
            setPasswordVisible(false);
        } catch (failure) {
            setError(inTenantWorkspace
                ? `${failure.message} (Sedang membuka workspace penyewa "${ispName}" / ${tenantSlug}. Untuk akun Pusat/Owner, klik "Kembali ke Panel Pusat".)`
                : failure.message);
        } finally {
            submitting.current = false;
            setPending(false);
        }
    }

    return (
        <div id="authOverlay" className="login-screen" style={hidden ? { display: 'none' } : undefined} aria-hidden={hidden || undefined}>
            <main className="login-layout">
                <div className="login-intro">
                    <div id="authBrandMark" className="brand-mark" dangerouslySetInnerHTML={{ __html: authBrand }} />
                    <div className="login-illustration-stage">
                        <img className="login-illustration" src={`${basePath}/assets/images/login-dashboard-illustration.png`}
                            width={1200} height={904} alt="" />
                    </div>
                    <div className="login-intro-copy">
                        <h1>Kelola layanan ISP.</h1>
                        <p>Pelanggan, tagihan, dan jaringan dalam satu dashboard.</p>
                    </div>
                </div>

                <section className="login-panel" aria-labelledby="loginTitle">
                    <h2 id="loginTitle">Masuk ke dashboard</h2>
                    <p>Gunakan akun staf untuk mengakses sistem.</p>
                    {inTenantWorkspace && (
                        <div style={{ margin: '-12px 0 18px', padding: '11px 13px', borderRadius: 10, background: 'rgba(14,165,233,0.09)', border: '1px solid rgba(14,165,233,0.34)', display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 10, flexWrap: 'wrap', fontSize: 12 }}>
                            <div>
                                <div style={{ fontWeight: 700, color: '#0369a1' }}>🏢 Workspace Penyewa: {ispName} ({tenantSlug})</div>
                                <div style={{ fontSize: 11, color: '#475569', marginTop: 2 }}>Gunakan akun penyewa, atau kembali ke Panel Pusat untuk akun Owner.</div>
                            </div>
                            <a href={`${basePath}/?tenant=default`} className="btn btn-ghost btn-sm" style={{ whiteSpace: 'nowrap', fontWeight: 700 }}>↩ Panel Pusat (Owner)</a>
                        </div>
                    )}

                    <form id="loginForm" aria-busy={pending} onSubmit={submit}>
                        <label htmlFor="loginUsername">Username atau email</label>
                        <input id="loginUsername" className="input" name="username" value={username}
                            onChange={event => setUsername(event.target.value)} autoComplete="username" required />

                        <label htmlFor="loginPassword">Kata sandi</label>
                        <div className="login-password-field">
                            <input id="loginPassword" className="input" type={passwordVisible ? 'text' : 'password'} name="password"
                                value={password} onChange={event => setPassword(event.target.value)} autoComplete="current-password" required />
                            <button type="button" className="login-password-toggle" onClick={() => setPasswordVisible(!passwordVisible)}>
                                {passwordVisible ? 'Sembunyikan' : 'Lihat'}
                            </button>
                        </div>

                        {error && <p id="loginError" className="login-error" role="alert">{error}</p>}
                        {status === 'failed' ? (
                            <>
                                <p className="login-error" role="alert">Dashboard gagal dimuat.</p>
                                <button className="btn btn-primary login-submit" type="button" onClick={() => window.location.reload()}>
                                    Muat ulang dashboard
                                </button>
                            </>
                        ) : (
                            <button className="btn btn-primary login-submit" type="submit" disabled={pending || status !== 'ready'}>
                                {pending ? 'Sedang masuk…' : status === 'starting' ? 'Menyiapkan dashboard…' : 'Masuk ke sistem'}
                            </button>
                        )}
                    </form>

                    <div className="login-portal-links">
                        <a href={`${basePath}/saas.php`}>Website SaaS</a>
                        <a href={`${basePath}/portal.php`}>Portal pelanggan</a>
                        <Link href={`${basePath}/hotspot/beli`}>Beli voucher WiFi <span aria-hidden="true">↗</span></Link>
                    </div>
                </section>
            </main>
        </div>
    );
}
