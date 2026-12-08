import type { ComponentType, SVGProps } from 'react'
import { Link } from 'react-router'
import { Card } from '@/components/ui/panel'
import { buttonClass } from '@/lib/uiStyles'

/**
 * Sidebar के वो modules जो अगले steps में बनेंगे। कोई नकली data नहीं — सिर्फ़ साफ़ संदेश।
 */
export function ComingSoonPage({
  title,
  description,
  icon: Icon,
}: {
  title: string
  description: string
  icon: ComponentType<SVGProps<SVGSVGElement>>
}) {
  return (
    <div className="space-y-6">
      <h1 className="text-2xl font-semibold tracking-tight text-slate-900">{title}</h1>
      <Card className="flex flex-col items-center px-6 py-16 text-center">
        <span className="grid size-14 place-items-center rounded-2xl bg-brand-50 text-brand-700">
          <Icon className="size-7" />
        </span>
        <h2 className="mt-5 text-lg font-semibold text-slate-900">{title} is on its way</h2>
        <p className="mt-2 max-w-md text-sm text-slate-500">{description}</p>
        <Link to="/dashboard" className={`${buttonClass('secondary')} mt-6`}>
          Back to dashboard
        </Link>
      </Card>
    </div>
  )
}
