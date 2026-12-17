import type { ReactNode } from 'react';
import { useT } from '@captaincore/i18n';

/** Original marks for the vendor catalog (not third-party trademark assets). */
export function VendorLogo({ driver, size = 40 }: { driver: string; size?: number }): ReactNode {
  const t = useT('captainai');
  const common = { width: size, height: size, viewBox: '0 0 40 40', role: 'img' as const };
  switch (driver) {
    case 'deepgram':
      return (
        <svg {...common} aria-label={t('aria_label.deepgram')}>
          <rect width="40" height="40" rx="10" fill="#13ef93" />
          <path
            d="M8 22c3-8 6-12 12-12s9 4 12 12"
            fill="none"
            stroke="#0b1f17"
            strokeWidth="2.5"
            strokeLinecap="round"
          />
          <circle cx="20" cy="26" r="3" fill="#0b1f17" />
        </svg>
      );
    case 'elevenlabs':
      return (
        <svg {...common} aria-label={t('aria_label.elevenlabs')}>
          <rect width="40" height="40" rx="10" fill="#0a0a0a" />
          <path
            d="M12 12v16M18 10v20M24 14v12M28 16v8"
            fill="none"
            stroke="#fff"
            strokeWidth="2.4"
            strokeLinecap="round"
          />
        </svg>
      );
    case 'openai':
      return (
        <svg {...common} aria-label={t('aria_label.openai')}>
          <rect width="40" height="40" rx="10" fill="#10a37f" />
          <circle cx="20" cy="20" r="9" fill="none" stroke="#fff" strokeWidth="2.2" />
          <path d="M20 11v18M12.5 15.5l15 9M12.5 24.5l15-9" stroke="#fff" strokeWidth="1.6" />
        </svg>
      );
    case 'google':
      return (
        <svg {...common} aria-label={t('aria_label.google_speech')}>
          <rect width="40" height="40" rx="10" fill="#fff" stroke="#dadce0" />
          <circle cx="20" cy="20" r="10" fill="none" stroke="#4285f4" strokeWidth="3" strokeDasharray="16 32" />
          <circle cx="20" cy="20" r="10" fill="none" stroke="#ea4335" strokeWidth="3" strokeDasharray="10 38" strokeDashoffset="-16" />
          <circle cx="20" cy="20" r="10" fill="none" stroke="#fbbc04" strokeWidth="3" strokeDasharray="8 40" strokeDashoffset="-26" />
          <circle cx="20" cy="20" r="10" fill="none" stroke="#34a853" strokeWidth="3" strokeDasharray="8 40" strokeDashoffset="-34" />
        </svg>
      );
    case 'amazon':
      return (
        <svg {...common} aria-label={t('aria_label.amazon_transcribe')}>
          <rect width="40" height="40" rx="10" fill="#232f3e" />
          <path d="M8 18c4 8 20 8 24 0" fill="none" stroke="#ff9900" strokeWidth="2.4" strokeLinecap="round" />
          <circle cx="14" cy="14" r="2" fill="#ff9900" />
          <circle cx="20" cy="12" r="2" fill="#ff9900" />
          <circle cx="26" cy="14" r="2" fill="#ff9900" />
        </svg>
      );
    default:
      return (
        <svg {...common} aria-label={t('aria_label.ai_vendor')}>
          <rect width="40" height="40" rx="10" fill="#5b6b7c" />
          <text x="20" y="25" textAnchor="middle" fill="#fff" fontSize="14" fontFamily="system-ui,sans-serif">
            AI
          </text>
        </svg>
      );
  }
}
