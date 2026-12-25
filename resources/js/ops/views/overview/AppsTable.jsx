import { t } from '../../i18n'
import { relative } from '../../lib/time'
import { Badge, DataTable, Section } from '../../ui'

const alarming = (value) => (value === '0' ? <span className="text-zinc-300">0</span> : <span className="font-semibold text-ops-fail">{value}</span>)

function columns() {
    return [
        { key: 'app', label: t('App'), className: 'w-full min-w-32 font-semibold text-zinc-900' },
        { key: 'health', label: t('Status'), render: (row) => row.health && <Badge tone={row.health.tone}>{t(row.health.label)}</Badge> },
        { key: 'last_seen', label: t('Last report'), className: 'whitespace-nowrap text-zinc-500', render: (row) => row.last_seen_iso && <span title={row.last_seen}>{relative(row.last_seen_iso)}</span> },
        { key: 'requests', label: t('Requests'), align: 'right', className: 'tabular-nums' },
        { key: 'server_errors', label: '5xx', align: 'right', className: 'tabular-nums', render: (row) => alarming(row.server_errors) },
        { key: 'failed_jobs', label: t('Failed jobs'), align: 'right', className: 'tabular-nums', render: (row) => alarming(row.failed_jobs) },
        { key: 'failed_runs', label: t('Failed schedules'), align: 'right', className: 'tabular-nums', render: (row) => alarming(row.failed_runs) },
        { key: 'open_incidents', label: t('Incidents'), align: 'right', className: 'tabular-nums', render: (row) => alarming(row.open_incidents) },
    ]
}

export function AppsTable({ apps }) {
    return (
        <Section title={t('Apps')} flush>
            <DataTable columns={columns()} rows={apps} rowKey={(row) => row.url} rowHref={(row) => row.url} flush />
        </Section>
    )
}
