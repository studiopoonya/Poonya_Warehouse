import { useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { motion } from 'framer-motion'
import { CalendarCheck, CheckCircle2, Download, Hammer, PackageX, Search, Trash2, TriangleAlert, Wallet, Wrench } from 'lucide-react'
import PageHeader from '../components/ui/PageHeader'
import StatCard from '../components/ui/StatCard'
import Modal from '../components/ui/Modal'
import { Card, CardHead } from '../components/ui/Card'
import { ApiError, Badge, EmptyState, Skeleton } from '../components/ui/Feedback'
import { stagger } from '../components/ui/motion'
import DamageReportModal from '../components/forms/DamageReportModal'
import { Damages as DamageApi } from '../api/endpoints'
import { blobErrorMessage, downloadFile, errorMessage } from '../api/client'
import { useFetch } from '../hooks/useFetch'
import { useAuth } from '../context/AuthContext'
import { useVenues } from '../context/VenueContext'
import { useToast } from '../context/ToastContext'
import { VenueDot } from '../utils/venueMeta'
import { DAMAGE_SOURCES, DAMAGE_STATUS, fmt, fmtDateTime, fmtRpShort, timeAgo } from '../utils/format'

const FILTERS = [
  { value: 'open', label: 'Belum beres' },
  { value: 'rusak', label: 'Rusak' },
  { value: 'servis', label: 'Diservis' },
  { value: 'done', label: 'Selesai' },
  { value: 'all', label: 'Semua' },
]

/** Langkah berikutnya dari status sekarang */
const NEXT = {
  rusak: ['servis', 'diperbaiki', 'diganti', 'dibuang'],
  servis: ['diperbaiki', 'diganti', 'dibuang'],
}

function StatusBadge({ r }) {
  const s = DAMAGE_STATUS[r.status] || { label: r.status, badge: '' }
  return <Badge tone={s.badge}>{s.label}</Badge>
}

/** Owner memproses laporan: diservis / diperbaiki / diganti baru / dibuang (bisa sebagian unit) */
function ProcessModal({ report, onClose, onDone }) {
  const toast = useToast()
  const [status, setStatus] = useState('')
  const [qty, setQty] = useState(1)
  const [note, setNote] = useState('')
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState(null)

  useEffect(() => {
    if (!report) return
    setStatus(NEXT[report.status]?.[0] || '')
    setQty(report.quantity)
    setNote('')
    setError(null)
  }, [report])

  if (!report) return <Modal open={false} onClose={onClose} />
  const n = Number(qty) || 0
  const bad = n < 1 || n > report.quantity

  const submit = async () => {
    setSaving(true)
    setError(null)
    try {
      await DamageApi.update(report.id, { status, quantity: n, note })
      toast(`${report.item.name}: ${n} ${report.item.unit} ${DAMAGE_STATUS[status].label.toLowerCase()}`)
      onDone()
      onClose()
    } catch (e) {
      setError(errorMessage(e))
    } finally {
      setSaving(false)
    }
  }

  return (
    <Modal
      open={!!report}
      onClose={onClose}
      title={`Proses ${report.item.name}`}
      footer={
        <>
          <button className="btn" onClick={onClose}>Batal</button>
          <button className="btn btn-dark" onClick={submit} disabled={saving || !status || bad}>{saving ? 'Menyimpan…' : 'Simpan'}</button>
        </>
      }
    >
      <div className="stack">
        <div className="damage-head">
          <div>
            <div style={{ fontWeight: 600 }}>{report.quantity} {report.item.unit} {report.item.name}</div>
            <div className="muted" style={{ fontSize: 12.5 }}>
              {report.venue.name} · <span className="mono">{report.code}</span>{report.description ? ` · “${report.description}”` : ''}
            </div>
          </div>
          <StatusBadge r={report} />
        </div>

        <div className="field">
          <label>Sekarang statusnya</label>
          <div className="status-options">
            {(NEXT[report.status] || []).map((k) => (
              <button type="button" key={k} className={`status-option ${status === k ? 'active' : ''}`} onClick={() => setStatus(k)}>
                <span className={`badge ${DAMAGE_STATUS[k].badge}`}>{DAMAGE_STATUS[k].label}</span>
                <span className="muted">{DAMAGE_STATUS[k].hint}</span>
              </button>
            ))}
          </div>
        </div>

        {report.quantity > 1 && (
          <div className="field">
            <label>Berapa {report.item.unit}? <span className="muted" style={{ fontWeight: 400 }}>(sisanya tetap {DAMAGE_STATUS[report.status].label.toLowerCase()})</span></label>
            <input className="input mono" type="number" inputMode="numeric" min="1" max={report.quantity} value={qty} onChange={(e) => setQty(e.target.value)} style={bad ? { borderColor: 'var(--danger)' } : undefined} />
          </div>
        )}

        <div className="field">
          <label>Catatan <span className="muted" style={{ fontWeight: 400 }}>(opsional)</span></label>
          <textarea className="textarea" value={note} onChange={(e) => setNote(e.target.value)} maxLength={500} placeholder="Contoh: servis di toko X, ganti beli di Tokopedia" />
        </div>

        {['diperbaiki', 'diganti'].includes(status) && <div className="hint-box ok"><CheckCircle2 size={15} /><span>{n} {report.item.unit} masuk lagi ke stok {report.venue.name}.</span></div>}
        {error && <div className="error-text">{error}</div>}
      </div>
    </Modal>
  )
}

export default function Damages() {
  const { isOwner } = useAuth()
  const { activeId } = useVenues()
  const toast = useToast()
  const [status, setStatus] = useState('open')
  const [search, setSearch] = useState('')
  const [reportOpen, setReportOpen] = useState(false)
  const [processing, setProcessing] = useState(null)
  const [exporting, setExporting] = useState(false)

  const venueFilter = isOwner ? activeId : null
  const { data, loading, error, reload } = useFetch(
    () => DamageApi.list({ status: isOwner ? status : 'all', venue_id: venueFilter }),
    [status, venueFilter, isOwner],
  )
  const list = useMemo(() => {
    const q = search.trim().toLowerCase()
    const all = data?.data || []
    return q ? all.filter((r) => `${r.item.name} ${r.code} ${r.description || ''} ${r.venue.name}`.toLowerCase().includes(q)) : all
  }, [data, search])
  const sum = data?.summary

  const cancel = async (r) => {
    if (!window.confirm(`Batalkan laporan ${r.code}? ${r.quantity} ${r.item.unit} ${r.item.name} dikembalikan ke stok.`)) return
    try {
      await DamageApi.remove(r.id)
      toast('Laporan dibatalkan, stok dikembalikan')
      reload()
    } catch (e) {
      toast(errorMessage(e), 'error')
    }
  }

  const exportExcel = async () => {
    setExporting(true)
    try { await downloadFile('/reports/damages', null, 'barang-rusak.xlsx') } catch (e) { toast(await blobErrorMessage(e), 'error') } finally { setExporting(false) }
  }

  return (
    <>
      <PageHeader
        title="Barang rusak"
        sub={[isOwner ? 'Lacak setiap barang rusak sampai diperbaiki, diganti baru, atau dibuang' : 'Laporkan barang yang rusak supaya owner bisa segera menggantinya']}
        actions={
          <>
            {isOwner && <button className="btn" onClick={exportExcel} disabled={exporting}><Download size={15} /> {exporting ? 'Menyiapkan…' : 'Export Excel'}</button>}
            <button className="btn btn-dark" onClick={() => setReportOpen(true)}><PackageX size={15} /> Lapor rusak</button>
          </>
        }
      />

      {error && <ApiError message={error} onRetry={reload} />}

      {isOwner && sum && (
        <motion.div className="grid grid-4" variants={stagger} initial="hidden" animate="show">
          <StatCard variant="highlight" label="Belum ditangani" icon={TriangleAlert} value={sum.open.rusak} suffix="unit" />
          <StatCard label="Sedang diservis" icon={Wrench} value={sum.open.servis} suffix="unit" />
          <StatCard label="Rusak bulan ini" icon={CalendarCheck} value={sum.month.reported} suffix="unit"
            foot={<span>{fmt(sum.month.diperbaiki)} diperbaiki · {fmt(sum.month.diganti)} diganti · {fmt(sum.month.dibuang)} dibuang</span>} />
          <StatCard variant="dark" label="Nilai barang rusak" icon={Wallet} value={sum.open.value} prefix="Rp"
            foot={<span>{fmtRpShort(sum.open.value)} belum bisa dipakai</span>} />
        </motion.div>
      )}

      <div className={isOwner ? 'grid grid-main mt' : 'mt'}>
        <div style={{ minWidth: 0 }}>
          <div className="toolbar">
            <div className="search" style={{ minWidth: 220 }}>
              <Search size={14} />
              <input placeholder="Cari barang, kode, keterangan…" value={search} onChange={(e) => setSearch(e.target.value)} />
            </div>
            {isOwner && (
              <div className="chips">
                {FILTERS.map((f) => (
                  <button key={f.value} className={`chip ${status === f.value ? 'active' : ''}`} onClick={() => setStatus(f.value)}>{f.label}</button>
                ))}
              </div>
            )}
          </div>

          {loading && !data ? (
            <div className="stack">{[0, 1, 2].map((i) => <Skeleton key={i} height={64} />)}</div>
          ) : list.length === 0 ? (
            <div className="card">
              <EmptyState
                icon={CheckCircle2}
                title={search ? 'Tidak ada yang cocok' : status === 'open' && isOwner ? 'Tidak ada barang rusak' : 'Belum ada laporan'}
                text={search ? null : isOwner ? 'Semua barang dalam kondisi bisa dipakai.' : 'Barang rusak yang kamu laporkan akan muncul di sini.'}
                action={!search && <button className="btn btn-dark" onClick={() => setReportOpen(true)}><PackageX size={15} /> Lapor rusak</button>}
              />
            </div>
          ) : (
            <div className="table-wrap">
              <table className="table responsive damage-table">
                <thead>
                  <tr><th>Barang</th><th>Lokasi</th><th className="num">Jumlah</th><th>Status</th><th>Dilaporkan</th>{isOwner && <th />}</tr>
                </thead>
                <tbody>
                  {list.map((r, i) => (
                    <motion.tr key={r.id} initial={{ opacity: 0, y: 6 }} animate={{ opacity: 1, y: 0 }} transition={{ delay: Math.min(i, 15) * 0.025 }}>
                      <td className="cell-main">
                        <div style={{ fontWeight: 500 }}>{r.item.name}</div>
                        <div className="muted" style={{ fontSize: 12 }}>
                          <span className="mono">{r.code}</span>{r.description ? ` · ${r.description}` : ''}
                        </div>
                        {r.resolution_note && <div className="muted" style={{ fontSize: 12 }}>↳ {r.resolution_note}</div>}
                      </td>
                      <td data-label="Lokasi">
                        <span className="row" style={{ gap: 6 }}><VenueDot venue={r.venue} />{r.venue.name}</span>
                        <div className="muted" style={{ fontSize: 11.5 }}>
                          {r.event ? <Link to={`/events/${r.event.id}`}>Event {r.event.name}</Link> : DAMAGE_SOURCES[r.source] || r.source}
                        </div>
                      </td>
                      <td data-label="Jumlah" className="num mono" style={{ whiteSpace: 'nowrap' }}><b>{fmt(r.quantity)}</b> <span className="muted">{r.item.unit}</span></td>
                      <td data-label="Status">
                        <StatusBadge r={r} />
                        <div className="muted" style={{ fontSize: 11.5, marginTop: 2 }}>
                          {r.open
                            ? (r.days_open >= 7 ? <span style={{ color: 'var(--danger)' }}>{r.days_open} hari belum beres</span> : r.status === 'servis' ? `sejak ${timeAgo(r.status_at)}` : 'belum ditangani')
                            : `${fmtDateTime(r.resolved_at)}${r.resolver ? ` · ${r.resolver}` : ''}`}
                        </div>
                      </td>
                      <td data-label="Dilaporkan">
                        <div>{r.reporter || '—'}</div>
                        <div className="muted" style={{ fontSize: 11.5 }}>{fmtDateTime(r.created_at)}</div>
                      </td>
                      {isOwner && (
                        <td className="cell-actions">
                          {r.open && (
                            <div className="row" style={{ gap: 6, justifyContent: 'flex-end' }}>
                              <button className="btn btn-sm btn-dark" onClick={() => setProcessing(r)}><Hammer size={13} /> Proses</button>
                              {r.can_cancel && <button className="icon-btn" title="Batalkan laporan (salah input)" aria-label="Batalkan laporan" onClick={() => cancel(r)}><Trash2 size={14} /></button>}
                            </div>
                          )}
                        </td>
                      )}
                    </motion.tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>

        {isOwner && sum && (
          <div className="stack">
            <Card>
              <CardHead title="Paling sering rusak" sub="90 hari terakhir" />
              {sum.top_items.length === 0 ? <div className="muted" style={{ fontSize: 13 }}>Belum ada data.</div> : sum.top_items.map((t, i) => (
                <div key={t.id} className="list-item">
                  <span className="li-icon" style={{ background: i === 0 ? 'var(--danger-soft)' : 'var(--surface-2)', color: i === 0 ? 'var(--danger)' : 'var(--text-2)', fontWeight: 600, fontSize: 12 }}>{i + 1}</span>
                  <div className="li-main">
                    <div className="li-title">{t.name}</div>
                    <div className="li-sub">{t.reports}× dilaporkan</div>
                  </div>
                  <b className="mono">{fmt(t.units)}</b> <span className="muted" style={{ fontSize: 12 }}>{t.unit}</span>
                </div>
              ))}
            </Card>
            <Card>
              <CardHead title="Cara pakai" />
              <ol className="damage-steps">
                <li><b>Lapor rusak</b> — staff/owner. Barang langsung keluar dari stok yang bisa dipakai.</li>
                <li><b>Proses</b> — tandai <i>Diservis</i> saat dibawa ke tempat servis.</li>
                <li>Selesai: <i>Diperbaiki</i> / <i>Diganti baru</i> (stok kembali) atau <i>Dibuang</i>.</li>
              </ol>
            </Card>
          </div>
        )}
      </div>

      <DamageReportModal open={reportOpen} onClose={() => setReportOpen(false)} defaultVenueId={venueFilter} onSaved={reload} />
      <ProcessModal report={processing} onClose={() => setProcessing(null)} onDone={reload} />
    </>
  )
}
