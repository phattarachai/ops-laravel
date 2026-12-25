import { usePage } from '@inertiajs/react'

import { t } from '../i18n'
import { Badge } from './Badge'

/** Nothing of an app the hub no longer hears from can be called healthy; what was wrong still shows. */
export function HealthBadge({ tone, label }) {
    const isSilent = Boolean(usePage().props.ops?.apps?.silent_since)

    return isSilent && label === 'Healthy' ? <Badge>{t('Silent')}</Badge> : <Badge tone={tone}>{t(label)}</Badge>
}
