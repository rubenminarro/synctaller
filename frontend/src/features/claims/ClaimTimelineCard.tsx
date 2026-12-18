import { useState, type ComponentType } from 'react'
import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import {
  IconArrowsSplit,
  IconCash,
  IconCertificate,
  IconChecklist,
  IconFileInvoice,
  IconFileText,
  IconFlag,
  IconPaperclip,
  IconShieldCheck,
  IconTool,
  type IconProps,
} from '@tabler/icons-react'
import { EmptyState, ErrorState, LoadingState } from '@/components/ui/States'
import type { Claim } from '@/features/claims/api'
import {
  CLAIM_TIMELINE_COLOR,
  claimTimelineApi,
  timelineLinkPath,
  type ClaimTimeline,
  type ClaimTimelineCategoryValue,
  type ClaimTimelineEvent,
} from '@/features/claims/timeline'
import { formatDate, formatDateTime, formatMoney } from '@/lib/format'

const ICONS: Record<ClaimTimelineCategoryValue, ComponentType<IconProps>> = {
  claim: IconShieldCheck,
  stage: IconFlag,
  budget: IconFileText,
  authorization: IconCertificate,
  document: IconPaperclip,
  requirement: IconChecklist,
  work_order: IconTool,
  allocation: IconArrowsSplit,
  invoice: IconFileInvoice,
  payment: IconCash,
}

/**
 * Línea de tiempo del siniestro (SIN-04): lo que pasó, del más reciente al más antiguo. La API ordena, arma los textos
 * y manda solo las categorías permitidas; acá solo se filtra por categoría.
 */
export function ClaimTimelineCard({ claim }: { claim: Claim }) {
  const query = useQuery({
    queryKey: ['claims', claim.id, 'timeline'],
    queryFn: () => claimTimelineApi.get(claim.id),
  })

  return (
    <div className="card">
      <div className="card-header">
        <h3 className="card-title">Línea de tiempo</h3>
      </div>
      {query.data ? (
        <TimelineBody timeline={query.data} />
      ) : query.error ? (
        <ErrorState error={query.error} onRetry={() => void query.refetch()} />
      ) : (
        <LoadingState />
      )}
    </div>
  )
}

export function TimelineBody({ timeline }: { timeline: ClaimTimeline }) {
  // Categorías ocultas por el filtro; vacío = todas visibles.
  const [hidden, setHidden] = useState<ClaimTimelineCategoryValue[]>([])
  const events = timeline.events.filter((event) => !hidden.includes(event.category.value))

  const toggle = (value: ClaimTimelineCategoryValue) =>
    setHidden((current) => (current.includes(value) ? current.filter((item) => item !== value) : [...current, value]))

  return (
    <>
      {timeline.categories.length > 1 && (
        <div className="card-body border-bottom">
          <div className="btn-list" role="group" aria-label="Filtrar por categoría">
            {timeline.categories.map((category) => {
              const active = !hidden.includes(category.value)
              return (
                <button
                  key={category.value}
                  type="button"
                  className={`btn btn-sm ${active ? 'btn-primary' : 'btn-outline-secondary'}`}
                  aria-pressed={active}
                  onClick={() => toggle(category.value)}
                >
                  {category.label}
                </button>
              )
            })}
          </div>
        </div>
      )}
      <div className="card-body">
        {events.length === 0 ? (
          <EmptyState title="Sin eventos" message={hidden.length > 0 ? 'No hay eventos para mostrar con estos filtros.' : undefined} />
        ) : (
          <ul className="timeline mb-0">
            {events.map((event) => (
              <TimelineItem key={event.key} event={event} />
            ))}
          </ul>
        )}
      </div>
    </>
  )
}

function TimelineItem({ event }: { event: ClaimTimelineEvent }) {
  const Icon = ICONS[event.category.value]
  const who = event.automatic ? 'Automático' : event.user_name

  return (
    <li className="timeline-event">
      <div className={`timeline-event-icon ${CLAIM_TIMELINE_COLOR[event.category.value]}`} title={event.category.label}>
        <Icon size={18} aria-hidden="true" />
      </div>
      <div className={`card timeline-event-card${event.voided ? ' opacity-75' : ''}`}>
        <div className="card-body">
          <div className="text-secondary small float-end text-end ms-2">
            {event.occurred_at ? formatDateTime(event.occurred_at) : formatDate(event.occurred_on)}
          </div>
          <h4 className="mb-1">
            {event.link ? (
              <Link to={timelineLinkPath(event.link)} className="link-primary">
                {event.title}
              </Link>
            ) : (
              event.title
            )}
            {event.voided_label && <span className="badge bg-red-lt ms-2">{event.voided_label}</span>}
          </h4>
          {event.description && <div className="text-secondary">{event.description}</div>}
          {event.reason && <div className="text-secondary">Motivo: {event.reason}</div>}
          {(event.amount !== null || who) && (
            <div className="small mt-1 d-flex flex-wrap gap-3">
              {event.amount !== null && (
                <span>
                  {formatMoney(event.amount)}
                  {event.amount_includes_tax !== null && <span className="text-secondary"> {event.amount_includes_tax ? 'con IVA' : 'sin IVA'}</span>}
                </span>
              )}
              {who && <span className="text-secondary">{who}</span>}
            </div>
          )}
        </div>
      </div>
    </li>
  )
}

