import type { ComponentType, ReactNode, SVGProps } from 'react'
import { Link } from 'react-router'
import {
  ArrowRightIcon,
  BotIcon,
  ChartIcon,
  CheckIcon,
  InboxIcon,
  MegaphoneIcon,
  TemplateIcon,
  UsersIcon,
} from '@/components/icons'
import { SystemStatusCard } from '@/components/SystemStatusCard'

type Feature = {
  title: string
  description: string
  icon: ComponentType<SVGProps<SVGSVGElement>>
}

const features: Feature[] = [
  {
    title: 'Shared Team Inbox',
    description: 'Every customer chat in one place. Assign conversations, add notes and reply together.',
    icon: InboxIcon,
  },
  {
    title: 'Broadcast Campaigns',
    description: 'Send approved template messages to thousands of opted-in contacts and track every delivery.',
    icon: MegaphoneIcon,
  },
  {
    title: 'Chatbots & Automation',
    description: 'Welcome messages, keyword replies and no-code flows that answer customers 24/7.',
    icon: BotIcon,
  },
  {
    title: 'Contacts CRM',
    description: 'Tags, segments and custom fields to organise customers and personalise every message.',
    icon: UsersIcon,
  },
  {
    title: 'Template Manager',
    description: 'Create WhatsApp message templates and follow their Meta approval status in real time.',
    icon: TemplateIcon,
  },
  {
    title: 'Analytics',
    description: 'Delivered, read and replied rates for every campaign and agent, at a glance.',
    icon: ChartIcon,
  },
]

const highlights = ['Official WhatsApp Business API', 'Multi-agent team inbox', 'No coding required']

export function HomePage() {
  return (
    <>
      {/* Hero */}
      <section className="relative overflow-hidden">
        <div
          className="pointer-events-none absolute inset-x-0 -top-40 -z-10 h-[32rem] bg-[radial-gradient(ellipse_at_top,var(--color-brand-100),transparent_65%)]"
          aria-hidden="true"
        />
        <div className="mx-auto grid max-w-6xl items-center gap-12 px-4 pb-20 pt-16 sm:px-6 md:pt-24 lg:grid-cols-2">
          <div>
            <span className="inline-flex items-center gap-2 rounded-full bg-brand-50 px-3 py-1 text-xs font-semibold text-brand-700 ring-1 ring-inset ring-brand-600/20">
              <span className="size-1.5 rounded-full bg-brand-500" />
              WhatsApp Business Platform
            </span>
            <h1 className="mt-5 text-4xl font-bold tracking-tight text-slate-900 sm:text-5xl">
              Grow your business with <span className="text-brand-600">WhatsApp</span> conversations
            </h1>
            <p className="mt-5 max-w-xl text-lg leading-relaxed text-slate-600">
              Engage customers, run broadcast campaigns, automate replies and manage your whole team inbox — all from
              one simple platform.
            </p>

            <div className="mt-8 flex flex-wrap gap-3">
              <Link
                to="/#features"
                className="inline-flex items-center gap-2 rounded-lg bg-brand-600 px-5 py-3 text-sm font-semibold text-white shadow-sm shadow-brand-600/30 transition hover:bg-brand-700"
              >
                Explore features
                <ArrowRightIcon className="size-4" />
              </Link>
              <Link
                to="/status"
                className="inline-flex items-center rounded-lg bg-white px-5 py-3 text-sm font-semibold text-slate-700 ring-1 ring-slate-300 transition hover:bg-slate-50"
              >
                View system status
              </Link>
            </div>

            <ul className="mt-8 flex flex-wrap gap-x-6 gap-y-2 text-sm text-slate-600">
              {highlights.map((item) => (
                <li key={item} className="flex items-center gap-2">
                  <CheckIcon className="size-4 text-brand-600" />
                  {item}
                </li>
              ))}
            </ul>
          </div>

          <ChatPreview />
        </div>
      </section>

      {/* Features */}
      <section id="features" className="scroll-mt-20 border-t border-slate-100 bg-slate-50/60 py-20">
        <div className="mx-auto max-w-6xl px-4 sm:px-6">
          <div className="mx-auto max-w-2xl text-center">
            <p className="text-sm font-semibold uppercase tracking-wider text-brand-600">Features</p>
            <h2 className="mt-2 text-3xl font-bold tracking-tight text-slate-900">
              Everything you need to sell and support on WhatsApp
            </h2>
          </div>

          <div className="mt-12 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
            {features.map(({ title, description, icon: Icon }) => (
              <article
                key={title}
                className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm transition hover:-translate-y-0.5 hover:shadow-md"
              >
                <span className="grid size-11 place-items-center rounded-xl bg-brand-50 text-brand-600">
                  <Icon className="size-5" />
                </span>
                <h3 className="mt-4 font-semibold text-slate-900">{title}</h3>
                <p className="mt-2 text-sm leading-relaxed text-slate-600">{description}</p>
              </article>
            ))}
          </div>
        </div>
      </section>

      {/* Backend connection */}
      <section className="py-20">
        <div className="mx-auto max-w-3xl px-4 sm:px-6">
          <div className="mb-6 text-center">
            <h2 className="text-2xl font-bold tracking-tight text-slate-900">Platform status</h2>
            <p className="mt-2 text-slate-600">Live connection between this app and the Laravel API.</p>
          </div>
          <SystemStatusCard />
        </div>
      </section>
    </>
  )
}

/** Hero के दाईं ओर दिखने वाला सजावटी chat mockup (सिर्फ़ दिखावे के लिए, असली data नहीं)। */
function ChatPreview() {
  return (
    <div className="relative mx-auto w-full max-w-md" aria-hidden="true">
      <div className="absolute -inset-4 -z-10 rounded-[2rem] bg-gradient-to-tr from-brand-200/60 to-sky-100/60 blur-2xl" />
      <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xl">
        <div className="flex items-center gap-3 border-b border-slate-100 bg-brand-700 px-4 py-3 text-white">
          <span className="grid size-9 place-items-center rounded-full bg-white/20 text-sm font-semibold">RS</span>
          <div>
            <p className="text-sm font-semibold">Rahul Sharma</p>
            <p className="text-xs text-brand-100">online</p>
          </div>
          <span className="ml-auto rounded-full bg-white/15 px-2 py-0.5 text-[11px] font-medium">Assigned to you</span>
        </div>

        <div className="space-y-3 bg-[#efeae2] px-4 py-5 text-sm">
          <Bubble side="in">Hi! Is my order #4821 shipped yet? 📦</Bubble>
          <Bubble side="out">Yes! It was shipped today and will reach you by Friday.</Bubble>
          <Bubble side="out">Track it here: track.example.com/4821</Bubble>
          <Bubble side="in">Great, thank you so much! 🙏</Bubble>
        </div>

        <div className="flex items-center gap-2 border-t border-slate-100 px-4 py-3">
          <div className="h-9 flex-1 rounded-full bg-slate-100 px-4 text-sm leading-9 text-slate-400">Type a reply…</div>
          <span className="grid size-9 place-items-center rounded-full bg-brand-600 text-white">
            <ArrowRightIcon className="size-4" />
          </span>
        </div>
      </div>
    </div>
  )
}

function Bubble({ side, children }: { side: 'in' | 'out'; children: ReactNode }) {
  return (
    <div className={`flex ${side === 'out' ? 'justify-end' : 'justify-start'}`}>
      <p
        className={`max-w-[80%] rounded-xl px-3 py-2 shadow-sm ${
          side === 'out' ? 'rounded-tr-sm bg-[#d9fdd3] text-slate-800' : 'rounded-tl-sm bg-white text-slate-800'
        }`}
      >
        {children}
      </p>
    </div>
  )
}
