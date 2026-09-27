/**
 * First-run onboarding checklist — backs the dismissible Dashboard setup card.
 * Step done-states are derived server-side from real signals (audit run, AI
 * provider chosen, site identity set, Google connected).
 */
import { getAPIBase, getDefaultHeaders } from './apiConfig'

export interface OnboardingStep {
  id: string
  label: string
  href: string
  done: boolean
  skipped: boolean
}

export interface OnboardingState {
  dismissed: boolean
  /** User finished the wizard (Go to Dashboard on the last step). */
  wizard_complete?: boolean
  /**
   * User closed the wizard and chose "Don't show again".
   * Dashboard must never show Setup Wizard entry points again.
   */
  wizard_suppressed?: boolean
  /**
   * True while within the ~3.5-day snooze window after Remind later / first show.
   * Caps Dashboard wizard prompts to about twice per week.
   */
  wizard_snoozed?: boolean
  /**
   * True after "Remind later" — hides the whole Finish Setting Up checklist
   * (not only the Setup Wizard button) until the snooze expires.
   */
  checklist_snoozed?: boolean
  /** Last Setup Wizard step index (0–4). */
  wizard_step?: number
  complete: boolean
  steps: OnboardingStep[]
}

export type OnboardingUpdate = {
  dismissed?: boolean
  skip?: string
  wizard_complete?: boolean
  /** Permanently hide Setup Wizard on the Dashboard. */
  wizard_suppressed?: boolean
  /** Snooze banner + checklist panel (~3.5 days). */
  wizard_remind_later?: boolean
  /** Record that the wizard CTA was shown (wizard prompts only). */
  wizard_shown?: boolean
  migration_done?: boolean
  /** Persist Setup Wizard progress (0–4). */
  wizard_step?: number
}

/** Fired when Remind later / Don't show again should hide Dashboard setup UI now. */
export const SETUP_PANEL_HIDE_EVENT = 'digispot-setup-panel-hide'

export function broadcastSetupPanelHide() {
  try {
    sessionStorage.setItem('digispot_setup_panel_hidden', '1')
  } catch {
    /* private mode */
  }
  if (typeof window !== 'undefined') {
    window.dispatchEvent(new Event(SETUP_PANEL_HIDE_EVENT))
  }
}

export function isSetupPanelHiddenLocally(): boolean {
  try {
    return sessionStorage.getItem('digispot_setup_panel_hidden') === '1'
  } catch {
    return false
  }
}

/** Clear local hide when the server says the checklist snooze has expired. */
export function syncSetupPanelLocalHide(state: OnboardingState) {
  if (state.checklist_snoozed || state.dismissed || state.complete) {
    return
  }
  try {
    sessionStorage.removeItem('digispot_setup_panel_hidden')
  } catch {
    /* private mode */
  }
}

export async function getOnboarding(): Promise<OnboardingState> {
  const res = await fetch(`${getAPIBase()}/onboarding`, { headers: getDefaultHeaders() })
  if (!res.ok) throw new Error(`onboarding ${res.status}`)
  const state = (await res.json()) as OnboardingState
  syncSetupPanelLocalHide(state)
  return state
}

export async function updateOnboarding(body: OnboardingUpdate): Promise<OnboardingState> {
  const res = await fetch(`${getAPIBase()}/onboarding`, {
    method: 'POST',
    headers: getDefaultHeaders(),
    body: JSON.stringify(body),
  })
  if (!res.ok) throw new Error(`onboarding ${res.status}`)
  const state = (await res.json()) as OnboardingState
  if (body.wizard_remind_later || body.wizard_suppressed || body.dismissed) {
    broadcastSetupPanelHide()
  }
  syncSetupPanelLocalHide(state)
  return state
}

/** Whether Dashboard should surface Setup Wizard entry points. */
export function shouldShowWizardPrompt(state: OnboardingState | null | undefined): boolean {
  if (!state) return false
  if (state.dismissed || state.wizard_complete || state.wizard_suppressed || state.wizard_snoozed) {
    return false
  }
  return true
}

/** Whether the Finish Setting Up checklist card should render. */
export function shouldShowSetupChecklist(state: OnboardingState | null | undefined): boolean {
  if (!state) return false
  if (state.dismissed || state.complete || state.checklist_snoozed) {
    return false
  }
  if (isSetupPanelHiddenLocally()) {
    return false
  }
  return true
}
