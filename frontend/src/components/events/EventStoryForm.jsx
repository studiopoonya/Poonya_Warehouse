import { AnimatePresence, motion } from 'framer-motion'
import { Check, MessageCircleHeart, Wrench } from 'lucide-react'

/**
 * Langkah 4 "Tell me about the event": cerita bebas dari staff +
 * pertanyaan apakah ada yang perlu di-improve dari sisi equipment (checkbox -> field muncul).
 * value: { story, needFix, feedback }
 */
export default function EventStoryForm({ value, onChange }) {
  const set = (patch) => onChange({ ...value, ...patch })
  const missingFeedback = value.needFix && !value.feedback.trim()

  return (
    <div className="stack">
      <div className="field">
        <label className="row" style={{ gap: 6 }}><MessageCircleHeart size={15} /> Ceritain event-nya dong</label>
        <textarea
          className="textarea story-textarea"
          value={value.story}
          maxLength={3000}
          onChange={(e) => set({ story: e.target.value })}
          placeholder="Gimana event-nya tadi? Ramai atau sepi, ada kejadian seru? Kalau tadi ada kendala juga boleh diceritain ya, misal telat setup, listrik mati, antrean panjang, klien komplain, atau alat bermasalah…"
        />
        <div className="muted" style={{ fontSize: 12 }}>Boleh dikosongkan, tapi cerita kamu bantu owner memperbaiki layanan.</div>
      </div>

      <div className={`improve-box ${value.needFix ? 'on' : ''}`}>
        <button type="button" className="improve-toggle" role="checkbox" aria-checked={value.needFix} onClick={() => set({ needFix: !value.needFix })}>
          <span className={`improve-check ${value.needFix ? 'on' : ''}`}>{value.needFix && <Check size={13} strokeWidth={3} />}</span>
          <span style={{ flex: 1, textAlign: 'left' }}>
            <span style={{ display: 'block', fontWeight: 600 }}>Ada yang perlu di-improve dari sisi equipment?</span>
            <span className="muted" style={{ fontSize: 12.5 }}>Misal alat kurang, sering error, perlu upgrade, atau perlu dibawa tambahan</span>
          </span>
          <Wrench size={16} color="var(--muted)" />
        </button>
        <AnimatePresence initial={false}>
          {value.needFix && (
            <motion.div initial={{ opacity: 0, height: 0 }} animate={{ opacity: 1, height: 'auto' }} exit={{ opacity: 0, height: 0 }} style={{ overflow: 'hidden' }}>
              <div className="field" style={{ padding: '0 14px 14px' }}>
                <label>Apa yang harus di-improve?</label>
                <textarea
                  className="textarea"
                  autoFocus
                  value={value.feedback}
                  maxLength={2000}
                  onChange={(e) => set({ feedback: e.target.value })}
                  placeholder="Contoh: lighting kurang terang untuk venue indoor, perlu 1 softbox lagi. Printer DNP sempat macet 2x."
                  style={missingFeedback ? { borderColor: 'var(--warn)' } : undefined}
                />
                {missingFeedback && <div className="muted" style={{ fontSize: 12, color: '#9a6100' }}>Tulis dulu apa yang perlu di-improve, atau hilangkan centangnya.</div>}
              </div>
            </motion.div>
          )}
        </AnimatePresence>
      </div>
    </div>
  )
}

/** true kalau form cerita boleh disimpan */
export const storyValid = (v) => !v.needFix || v.feedback.trim().length > 0
