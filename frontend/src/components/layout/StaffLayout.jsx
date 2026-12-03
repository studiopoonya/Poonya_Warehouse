import { useEffect } from 'react'
import { Link, NavLink, useLocation, useOutlet } from 'react-router-dom'
import { CalendarCheck, PackageX } from 'lucide-react'
import { AnimatePresence, motion } from 'framer-motion'
import UserMenu from './UserMenu'
import { pageTransition } from '../ui/motion'

/**
 * Tampilan staff: hanya form logistik event.
 * Tanpa sidebar / navigasi bawah — cukup header kecil + konten di tengah.
 */
export default function StaffLayout() {
  const location = useLocation()
  const outlet = useOutlet()

  useEffect(() => { window.scrollTo({ top: 0 }) }, [location.pathname])

  return (
    <div className="staff-shell">
      <header className="staff-header">
        <Link to="/events" className="staff-brand">
          <span className="brand-logo" style={{ width: 32, height: 32, padding: 7, gap: 2.5, borderRadius: 10 }}><span /><span /><span /><span /></span>
          <span>
            <span className="brand-name" style={{ display: 'block', lineHeight: 1.2 }}>Poonya</span>
            <span className="brand-sub" style={{ display: 'block' }}>Logistik event</span>
          </span>
        </Link>
        <nav className="staff-nav">
          <NavLink to="/events" className={({ isActive }) => `staff-nav-link ${isActive ? 'active' : ''}`}><CalendarCheck size={15} /> <span>Event</span></NavLink>
          <NavLink to="/damages" className={({ isActive }) => `staff-nav-link ${isActive ? 'active' : ''}`}><PackageX size={15} /> <span>Barang rusak</span></NavLink>
        </nav>
        <div style={{ marginLeft: 'auto' }}>
          <UserMenu variant="compact" />
        </div>
      </header>

      <main className="staff-main">
        <AnimatePresence mode="wait">
          <motion.div key={location.pathname} {...pageTransition}>
            {outlet}
          </motion.div>
        </AnimatePresence>
      </main>
    </div>
  )
}
