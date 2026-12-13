import type { AssessStatus, TaxStatus } from '@/data/reference'
import type { Tone } from '@/components/StatusBadge.vue'

export const assessTone: Record<AssessStatus, Tone> = {
  Assessed: 'ok',
  'For appraisal': 'warn',
  Unassessed: 'bad',
  Draft: 'neutral',
}

export const taxTone: Record<TaxStatus, Tone> = {
  Paid: 'info',
  Delinquent: 'bad',
  Unpaid: 'warn',
  '—': 'neutral',
}
