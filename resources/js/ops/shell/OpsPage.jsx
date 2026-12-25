import { Head, usePage } from '@inertiajs/react'

import { t } from '../i18n'
import { AppPicker } from './AppPicker'
import { useLayout } from './LayoutContext'

export function OpsPage({ title, toolbar, children }) {
    const Layout = useLayout()
    const { ops } = usePage().props

    return (
        <>
            <Head title={title ? `${t(title)} · Ops` : 'Ops'} />
            <Layout
                toolbar={
                    ops?.apps ? (
                        <div className="flex items-center gap-2">
                            <AppPicker />
                            {toolbar}
                        </div>
                    ) : (
                        toolbar
                    )
                }
            >
                {ops?.apps?.silent_since && <p className="mb-2 font-medium text-ops-fail">{t('Silent since :time', { time: ops.apps.silent_since })}</p>}
                {children}
            </Layout>
        </>
    )
}
