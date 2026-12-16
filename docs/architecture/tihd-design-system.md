# TIHD.TV Customer Web Design System & Architecture

## Brand Identity
- **Customer-Facing Brand:** `tihd.tv`
- **Monogram Asset:** `apps/web/public/branding/tihd-monogram.png` (extracted from `TIHD_seamless_loop.mp4`, zero bottom wordmark)
- **Animated Brand Loader:** `apps/web/public/branding/tihd-loader.mp4` rendered via `BrandLoader` (`apps/web/src/components/ui/BrandLoader.tsx`) on `app/loading.tsx` and full-screen initialization states, with automatic poster fallback for `prefers-reduced-motion`, Save-Data / 2G connections, or playback failure.
- **Favicon:** `apps/web/src/app/icon.png`
- **Compatibility Preservation:** Internal storage/cookie/event identifiers (`noor_session`, `noor_token`, `noor_locale`, `noor_profile_id`, `noor_device_id`, `noor_analytics_*`) remain unchanged to preserve existing backend/auth contracts.

## Semantic Color Tokens (`apps/web/src/app/globals.css`)
| Token | Value | Usage |
| --- | --- | --- |
| `--background` | `#090B0D` | Primary page canvas |
| `--background-secondary` | `#101318` | Elevated containers, panels, summary cards |
| `--surface` | `#171B20` | Media cards, inputs, genre tiles |
| `--surface-hover` | `#20252C` | Interactive surface hover |
| `--gold` | `#E5B45F` | Primary CTAs, active nav underline, progress bars, VIP badges |
| `--gold-hover` | `#F2C778` | Primary CTA hover |
| `--foreground` | `#F5F5F5` | Primary headings and body copy |
| `--foreground-secondary` | `#A7ADB8` | Metadata, descriptions, links |
| `--foreground-muted` | `#777F89` | Subdued labels and placeholders |
| `--border` | `rgba(255, 255, 255, 0.08)` | Subtle structural borders |
| `--live` | `#EF4444` | Live TV indicators |
| `--success` | `#22C55E` | Verified confirmations |

## Typography & Layout Gutters
- **Fonts:** `Inter` (`--font-sans`) + `Noto_Sans_Bengali` (`--font-bn`) via `next/font/google` in `apps/web/src/app/layout.tsx`.
- **Fluid Container (`.tihd-container`):** `16px` mobile, `24px` tablet (`>= 640px`), `3.5vw` desktop (`>= 1024px`).

## Reusable Component & Route Structure
- **Navigation:** `Navbar` (desktop top bar with TIHD monogram, `Home`, `TV Shows`, `Movies`, `Explore`, `Live TV`, `Kids`, live search popover with recent searches, language selector, notifications, profile, `Subscribe`) + `MobileBottomNav` (`Home`, `Explore`, `Live TV`, `My List`, `Account`, hidden during `/watch/*`).
- **Homepage Sections (`HomeSection`):**
  - `HeroBanner`: Full-width desktop backdrop (`65–78vh`), left editorial stack, `+ My List` & `Watch Now`, mobile touch-swipe portrait hero.
  - `ContinueWatchingRow`: Horizontal progress cards (`watched_time`/`total_time` bar + dismiss).
  - `MediaRow` / `MediaCard`: `2:3` poster rows (`Trending Now`, `Top 10` with real rank badges, `Popular Movies`) and `16:9` landscape rows (`Originals`, `Kids & Family`, `Waz & Educational Videos`).
  - `LiveNowSection`: `16:9` live channel cards with red `LIVE` indicator linking directly to `/live-tv?channel=...`.
  - **Explore by Genre:** Real `/genre-list` tiles linking to filtered `/movies?genre=...`.
  - **Configured Collection Banner & App Availability:** Rendered strictly from backend `homepageConfig.premium_card` and explicit environment app URLs.
- **Discovery Routes:** `/movies`, `/tv-shows`, `/explore`, `/kids`, `/coming-soon`, `/library`, `/videos`, `/live-tv`, `/search`, `/watchlist`, `/blog`, `/pages/[slug]`.
