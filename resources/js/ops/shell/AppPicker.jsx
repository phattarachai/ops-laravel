import { router, usePage } from '@inertiajs/react'
import { Boxes } from 'lucide-react'

import { t } from '../i18n'
import { Dropdown, DropdownOption, DropdownSection } from '../ui/Dropdown'

const PERIOD = ['window', 'from', 'to']

export function AppPicker() {
    const { ops } = usePage().props
    const { selected, options } = ops.apps

    function select(app) {
        const query = new URLSearchParams(window.location.search)
        const period = Object.fromEntries(PERIOD.filter((name) => query.has(name)).map((name) => [name, query.get(name)]))
        const page = ops.nav.find((item) => item.active && !item.external)?.url ?? ops.home_url

        router.get(page, { ...period, app })
    }

    return (
        <Dropdown icon={Boxes} label={options.find((option) => option.value === selected)?.label ?? t('All apps')} title={t('App')} align="right">
            {({ close }) => (
                <DropdownSection title={t('App')}>
                    {[{ value: 'all', label: t('All apps') }, ...options].map((option) => (
                        <DropdownOption
                            key={option.value}
                            selected={selected === option.value}
                            onSelect={() => {
                                close()
                                select(option.value)
                            }}
                        >
                            {option.label}
                        </DropdownOption>
                    ))}
                </DropdownSection>
            )}
        </Dropdown>
    )
}
