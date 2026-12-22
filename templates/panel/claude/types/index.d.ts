/** What `muster panel --json` prints. The panel draws what it is given and nothing else. */
export type Item = { label: string; state: 'done' | 'now' | 'todo' }

export type Current = {
  run: string
  slug: string
  size: string | null
  type: string | null
  risky: boolean
  repos: string[]
  step: string | null
  step_age: number | null
  tool: string | null
  checklist: Item[]
  done: number
  total: number
  decision: string | null
  built_by: string[]
  review: { ok: boolean; text: string }
  /** A judge run: the pull request it judges ("<repo> #<n>") and its verdict once given. */
  pr?: string | null
  verdict?: string | null
  /** Minutes for a task of its size, minutes used since it started, and whether it is past them. */
  budget?: number | null
  minutes?: number | null
  over_budget?: boolean
  rounds?: { review: number; fix: number }
  connected: { ok: boolean; text: string } | null
}

export type Check = {
  repo: string
  commit: string | null
  branch: string | null
  dirty: boolean | null
  need: string
  best: string | null
  gate: 'open' | 'closed' | 'no checks'
  why: string
}

export type Repo = {
  name: string
  cloned: boolean
  branch: string | null
  uncommitted: number | null
  base: string | null
  ahead: number | null
  behind: number | null
  prs: number | null
}

export type Panel = {
  project: string | null
  mode: string
  /** Set when the panel was asked for one session: the run that session is tied to, or null. */
  session?: { task: string | null } | null
  current: Current | null
  waiting: { task: string | null; text: string }[]
  checks: Check[]
  sites: { task: string; address: string | null; started: string | null; kind: string }[]
  tasks: { run: string; slug: string; decision: string | null; step: string | null; tool?: string | null }[]
  /** Open tasks marked done and not closed yet: counted, not listed. */
  finished?: number
  repos: Repo[]
}

/** The last good answer of `muster panel --json` and when it came; `problem` says why there is none, or that the last load failed. */
export type Seen = { panel: Panel | null; problem: string | null; at: number | null }

declare module 'claude-code' {
  interface PluginState {
    'muster-panel': { seen: Shaped<Seen>; isDismissed: boolean }
  }
}
