// The Muster panel, docked beside the chat. It draws what `muster panel --json` prints for this session
// and adds this session's agents, which only the coding tool itself knows.
import { atom, read, update } from 'claude-code'
import type { EngineInterface, Register } from 'claude-code'

import type { Panel, Seen } from '../types'

const PANE = 'muster-panel'
const TITLE = 'MUSTER'
const WIDTH = 52
const EVERY_MS = 5000

const seen = atom({ plugin: 'muster-panel', key: 'seen' } as const, { panel: null, problem: null } as Seen, {
  shape: 'seen-1',
})

const age = (seconds: number | null) => {
  if (seconds === null) return ''
  if (seconds < 90) return `${seconds}s ago`
  if (seconds < 5400) return `${Math.round(seconds / 60)}m ago`
  if (seconds < 172800) return `${Math.round(seconds / 3600)}h ago`

  return `${Math.round(seconds / 86400)}d ago`
}

const clock = (ms: number) => {
  const total = Math.max(0, Math.floor(ms / 1000))

  return `${String(Math.floor(total / 60)).padStart(2, '0')}:${String(total % 60).padStart(2, '0')}`
}

const count = (n: number) => (n >= 1000000 ? `${(n / 1000000).toFixed(1)}M` : n >= 1000 ? `${Math.round(n / 1000)}k` : `${n}`)

const isLive = (status: string) => status === 'running' || status === 'pending' || status === 'waiting'

// The folder `muster` answered from last: a session whose shell moved into a repo still finds its workspace.
let root: string | null = null

async function ask($: EngineInterface, dir: string, id: string): Promise<Panel | null> {
  try {
    const ran = await $.process.run(['muster', 'panel', '--json', '--session', id, '--dir', dir], { timeoutMs: 20000 })
    if (ran.exitCode !== 0) return null

    return JSON.parse(ran.stdout) as Panel
  } catch {
    return null
  }
}

async function refresh($: EngineInterface): Promise<void> {
  const id = await $.session.id()
  let dir = root ?? (await $.session.cwd())
  let panel: Panel | null = null
  // Up to six folders above the session's own: the workspace is where project/muster.json is.
  for (let step = 0; step < 6; step++) {
    panel = await ask($, dir, id)
    if (panel !== null) {
      root = dir
      break
    }
    const up = dir.replace(/\/[^/]+\/?$/, '')
    if (up === dir || up === '') break
    dir = up
  }
  const next: Seen = panel === null ? { panel: null, problem: 'No Muster workspace here, or the muster command is not installed.' } : { panel, problem: null }
  await update($, seen, () => next)
  $.ui.invalidate('ui.render')
}

export const register: Register = on => {
  on('session.start', async ($, e, next) => {
    await $.command.register({ name: 'muster-panel', description: 'Show the Muster panel: the current task, what waits on you, checks, sites, repos' })
    if (e.isInteractive) void $.ui.open({ id: PANE, title: TITLE, columns: WIDTH }).catch(() => undefined)
    void refresh($)
    $.clock.every(EVERY_MS, () => void refresh($))

    return next(e)
  })

  on('command.run', { command: 'muster-panel' }, async $ => {
    await $.ui.open({ id: PANE, title: TITLE, columns: WIDTH })
    await refresh($)

    return { text: 'Muster panel opened.' }
  })

  // A step just recorded shows at once, not at the next tick.
  on('tool.call', { tool: 'Bash' }, async ($, e, next) => {
    const ran = await next(e)
    if (typeof e.command === 'string' && /\bmuster\s/.test(e.command)) void refresh($)

    return ran
  })

  on('ui.render', { component: 'Pane', requestId: PANE }, async ($, e) => {
    const { Box, Text } = $.ui.resolve(e)
    const { panel, problem } = await read($, seen)
    if (panel === null) {
      return (
        <Box flexDirection="column">
          <Text dimColor>{problem ?? 'Reading the workspace...'}</Text>
        </Box>
      )
    }
    let agents: Awaited<ReturnType<typeof $.agent.list>> = []
    try {
      agents = await $.agent.list()
    } catch {
      agents = []
    }
    const cur = panel.current
    const facts = cur === null ? '' : [cur.type, cur.size, cur.risky ? 'risky' : null, cur.tool ? `by ${cur.tool}` : null].filter(Boolean).join(', ')
    const now = Date.now()
    const tokens = agents.reduce((sum, one) => sum + (one.tokenCount ?? 0), 0)

    return (
      <Box flexDirection="column">
        <Text dimColor>
          {panel.project ?? ''} · {panel.mode} mode
        </Text>

        <Text> </Text>
        <Text bold color="cyan">
          CURRENT TASK
        </Text>
        {cur === null && <Text dimColor>No open task. Start one: muster run &lt;slug&gt;</Text>}
        {cur !== null && (
          <Box flexDirection="column">
            <Text bold>{cur.slug}</Text>
            {facts !== '' && <Text dimColor>{facts}</Text>}
            {cur.step === null ? (
              <Text color="yellow">no step recorded yet</Text>
            ) : (
              <Text>
                {cur.step}
                {cur.total > 0 ? `  ${cur.done}/${cur.total}` : ''}
              </Text>
            )}
            {cur.step !== null && <Text color={(cur.step_age ?? 0) > 900 ? 'yellow' : undefined} dimColor={(cur.step_age ?? 0) <= 900}>{`recorded ${age(cur.step_age)}`}</Text>}
            {cur.checklist.map(item =>
              item.state === 'done' ? (
                <Text dimColor>{`[x] ${item.label}`}</Text>
              ) : item.state === 'now' ? (
                <Text color="yellow">{`[>] ${item.label}`}</Text>
              ) : (
                <Text dimColor>{`[ ] ${item.label}`}</Text>
              ),
            )}
            {cur.decision !== null && <Text>{`report: ${cur.decision}`}</Text>}
          </Box>
        )}

        <Text> </Text>
        <Text bold color="cyan">
          {panel.waiting.length > 0 ? `WAITING ON YOU (${panel.waiting.length})` : 'WAITING ON YOU'}
        </Text>
        {panel.waiting.length === 0 && <Text dimColor>Nothing.</Text>}
        {panel.waiting.map(one => (
          <Text color="yellow">{`! ${one.text}${one.task !== null && one.task !== cur?.run ? `  (${one.task})` : ''}`}</Text>
        ))}

        {agents.length > 0 && <Text> </Text>}
        {agents.length > 0 && (
          <Text bold color="cyan">
            {`AGENTS (${agents.filter(one => isLive(one.status)).length} running, ${count(tokens)} tokens)`}
          </Text>
        )}
        {agents.map(one => (
          <Box flexDirection="column">
            <Text color={isLive(one.status) ? 'green' : undefined} dimColor={!isLive(one.status)}>
              {`${isLive(one.status) ? clock(now - one.startTime) : one.status} · ${count(one.tokenCount ?? 0)}${one.model ? ` · ${one.model}` : ''}`}
            </Text>
            <Text dimColor>{`  ${one.type} · ${one.description}`}</Text>
          </Box>
        ))}

        <Text> </Text>
        <Text bold color="cyan">
          CHECKS
        </Text>
        {panel.checks.length === 0 && <Text dimColor>{cur === null ? 'No task.' : 'The task names no repo yet.'}</Text>}
        {panel.checks.map(row => (
          <Box flexDirection="column">
            <Text color={row.gate === 'open' ? 'green' : row.gate === 'closed' ? 'red' : 'yellow'}>
              {`${row.gate === 'open' ? 'gate open' : row.gate === 'closed' ? 'gate closed' : 'no checks'} · ${row.repo}`}
            </Text>
            <Text dimColor>{`  ${row.branch ?? ''}${row.commit ? ` @ ${row.commit}` : ''}${row.dirty ? ', uncommitted' : ''}`}</Text>
            <Text dimColor>{`  ${row.gate === 'open' ? `passed ${row.best}, needs ${row.need}` : `needs ${row.need}: ${row.why}`}`}</Text>
          </Box>
        ))}

        {cur !== null && <Text color={cur.review.ok ? 'green' : 'red'}>{cur.review.ok ? 'review ok' : 'review open'}</Text>}
        {cur !== null && <Text dimColor>{`  ${cur.review.text}`}</Text>}
        {cur !== null && cur.connected !== null && cur.connected !== undefined && <Text color={cur.connected.ok ? 'green' : 'red'}>{cur.connected.ok ? 'other repos ok' : 'other repos open'}</Text>}
        {cur !== null && cur.connected !== null && cur.connected !== undefined && <Text dimColor>{`  ${cur.connected.text}`}</Text>}

        <Text> </Text>
        <Text bold color="cyan">
          TEST SITES
        </Text>
        {panel.sites.length === 0 && <Text dimColor>None running.</Text>}
        {panel.sites.map(site => (
          <Box flexDirection="column">
            <Text>{site.address ?? '?'}</Text>
            <Text dimColor>{`  ${site.task}, ${site.kind}`}</Text>
          </Box>
        ))}

        <Text> </Text>
        <Text bold color="cyan">
          {panel.tasks.length > 0 ? `OTHER TASKS (${panel.tasks.length})` : 'OTHER TASKS'}
        </Text>
        {panel.tasks.length === 0 && <Text dimColor>None.</Text>}
        {panel.tasks.map(task => (
          <Text>{`${task.slug}  ${task.step ?? task.decision ?? 'no step yet'}`}</Text>
        ))}

        <Text> </Text>
        <Text bold color="cyan">
          REPOS
        </Text>
        {panel.repos.map(repo => (
          <Box flexDirection="column">
            <Text bold>{repo.name}</Text>
            <Text dimColor={!repo.uncommitted && !repo.behind} color={repo.uncommitted || repo.behind ? 'yellow' : undefined}>
              {repo.cloned
                ? `  ${[
                    repo.branch,
                    repo.uncommitted ? `${repo.uncommitted} uncommitted` : 'clean',
                    repo.base === null ? null : repo.ahead || repo.behind ? `${repo.ahead ? `${repo.ahead} ahead ` : ''}${repo.behind ? `${repo.behind} behind ` : ''}${repo.base}` : `level with ${repo.base}`,
                    repo.prs === null ? null : `${repo.prs} open PR${repo.prs === 1 ? '' : 's'}`,
                  ]
                    .filter(Boolean)
                    .join(' · ')}`
                : '  not cloned'}
            </Text>
          </Box>
        ))}
      </Box>
    )
  })
}
