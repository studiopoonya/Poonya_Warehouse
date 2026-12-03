import { useEffect, useMemo, useState } from 'react'
import { TriangleAlert } from 'lucide-react'
import Modal from '../ui/Modal'
import Segmented from '../ui/Segmented'
import { Damages } from '../../api/endpoints'
import { errorMessage } from '../../api/client'
import { useToast } from '../../context/ToastContext'
import { useAuth } from '../../context/AuthContext'
import { DAMAGE_SOURCES } from '../../utils/format'

const SOURCE_OPTIONS = ['harian', 'opname', 'lainnya'].map((v) => ({ value: v, label: DAMAGE_SOURCES[v] }))

/**
 * Lapor barang rusak (owner & staff). Barang langsung keluar dari stok yang bisa dipakai.
 * defaultVenueId / defaultItemId: dibuka dari halaman venue / baris barang tertentu.
 */
export default function DamageReportModal({ open, onClose, defaultVenueId, defaultItemId, onSaved }) {
  const toast = useToast()
  const { user } = useAuth()
  const [opts, setOpts] = useState(null)
  const [form, setForm] = useState({})
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState(null)

  useEffect(() => {
    if (!open) return
    setError(null)
    setForm({ venue_id: String(defaultVenueId ?? user?.venue?.id ?? ''), item_id: defaultItemId ? String(defaultItemId) : '', quantity: 1, source: 'harian', description: '' })
    Damages.options()
      .then((o) => {
        setOpts(o)
        // belum ada venue terpilih -> venue pertama
        setForm((f) => (f.venue_id ? f : { ...f, venue_id: String(o.venues[0]?.id ?? '') }))
      })
      .catch((e) => setError(errorMessage(e)))
  }, [open, defaultVenueId, defaultItemId, user])

  // barang yang ada di venue terpilih, dikelompokkan per kategori
  const groups = useMemo(() => {
    if (!opts) return []
    const map = new Map()
    opts.items.forEach((it) => {
      const s = it.stocks.find((x) => x.venue_id === Number(form.venue_id))
      if (!s || s.available <= 0) return
      const key = it.category || 'Lainnya'
      if (!map.has(key)) map.set(key, [])
      map.get(key).push({ ...it, available: s.available, quantity: s.quantity })
    })
    return [...map.entries()].sort(([a], [b]) => a.localeCompare(b))
  }, [opts, form.venue_id])

  const item = groups.flatMap(([, list]) => list).find((i) => i.id === Number(form.item_id))
  const qty = Number(form.quantity) || 0
  const over = item && qty > item.available

  // ganti venue -> barang yang dipilih mungkin tidak ada di venue baru
  useEffect(() => {
    if (opts && form.item_id && !item) setForm((f) => ({ ...f, item_id: '' }))
  }, [opts, form.venue_id]) // eslint-disable-line react-hooks/exhaustive-deps

  const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }))

  const submit = async (e) => {
    e?.preventDefault()
    setSaving(true)
    setError(null)
    try {
      const r = await Damages.create({ ...form, venue_id: Number(form.venue_id), item_id: Number(form.item_id), quantity: qty })
      toast(`${r.item.name} dilaporkan rusak (${r.code})`)
      onSaved?.(r)
      onClose()
    } catch (err) {
      setError(errorMessage(err))
    } finally {
      setSaving(false)
    }
  }

  return (
    <Modal
      open={open}
      onClose={onClose}
      title="Lapor barang rusak"
      footer={
        <>
          <button className="btn" onClick={onClose}>Batal</button>
          <button className="btn btn-red" onClick={submit} disabled={saving || !item || qty < 1 || over}>
            {saving ? 'Menyimpan…' : 'Laporkan rusak'}
          </button>
        </>
      }
    >
      <form className="stack" onSubmit={submit}>
        <div className="field">
          <label>Lokasi barang</label>
          <select className="select" value={form.venue_id || ''} onChange={set('venue_id')}>
            {(opts?.venues || []).map((v) => <option key={v.id} value={v.id}>{v.name}</option>)}
          </select>
        </div>

        <div className="field">
          <label>Barang yang rusak</label>
          <select className="select" value={form.item_id || ''} onChange={set('item_id')} disabled={!opts}>
            <option value="">{opts ? (groups.length ? 'Pilih barang' : 'Tidak ada barang di lokasi ini') : 'Memuat…'}</option>
            {groups.map(([cat, list]) => (
              <optgroup key={cat} label={cat}>
                {list.map((it) => <option key={it.id} value={it.id}>{it.name} — ada {it.available} {it.unit}</option>)}
              </optgroup>
            ))}
          </select>
        </div>

        <div className="field">
          <label>Jumlah rusak {item && <span className="muted" style={{ fontWeight: 400 }}>(maks. {item.available} {item.unit})</span>}</label>
          <input
            className="input mono"
            type="number"
            inputMode="numeric"
            min="1"
            max={item?.available}
            value={form.quantity ?? ''}
            onChange={set('quantity')}
            style={over ? { borderColor: 'var(--danger)' } : undefined}
          />
          {over && <div className="error-text">Hanya ada {item.available} {item.unit} di lokasi ini.</div>}
        </div>

        <div className="field">
          <label>Ketahuan rusak saat</label>
          <Segmented options={SOURCE_OPTIONS} value={form.source} onChange={(v) => setForm((f) => ({ ...f, source: v }))} />
        </div>

        <div className="field">
          <label>Kerusakannya apa?</label>
          <textarea className="textarea" value={form.description || ''} onChange={set('description')} maxLength={500} placeholder="Contoh: lensa retak, kabel putus, tidak mau menyala" />
        </div>

        <div className="hint-box">
          <TriangleAlert size={15} />
          <span>Barang ini langsung dikeluarkan dari stok yang bisa dipakai. Rusak saat event? Laporkan lewat <b>laporan pulang event</b>.</span>
        </div>

        {error && <div className="error-text">{error}</div>}
      </form>
    </Modal>
  )
}
