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
  current: Current | null
  waiting: { task: string | null; text: string }[]
  checks: Check[]
  sites: { task: string; address: string | null; started: string | null; kind: string }[]
  tasks: { run: string; slug: string; decision: string | null; step: string | null }[]
  repos: Repo[]
}

/** The last answer of `muster panel --json`, or why there is none. */
export type Seen = { panel: Panel | null; problem: string | null; at: number | null }

declare module 'claude-code' {
  interface PluginState {
    'muster-panel': { seen: Shaped<Seen>; isDismissed: boolean }
  }
}
