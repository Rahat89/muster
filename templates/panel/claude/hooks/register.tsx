// The Muster panel, docked beside the chat. It draws what `muster panel --json` prints for this session
// and adds this session's agents, which only the coding tool itself knows.
import { atom, read, update } from 'claude-code'
import type { EngineInterface, Register } from 'claude-code'

import type { Panel, Seen } from '../types'

const PANE = 'muster-panel'
const TITLE = 'MUSTER'
const WIDTH = 56

// The palette: one look, used everywhere in the pane.
const CYAN = '#00E5FF'
const MAGENTA = '#FF2BD6'
const GREEN = '#39FF14'
const AMBER = '#FFB000'
const RED = '#FF3B3B'

const cut = (text: string, width: number) => (text.length <= width ? text : text.slice(0, Math.max(1, width - 1)) + '…')

const bar = (done: number, total: number, cells: number) => {
  const share = total > 0 ? Math.min(1, Math.max(0, done / total)) : 0
  const filled = Math.round(share * cells)

  return { on: '▰'.repeat(filled), off: '▱'.repeat(Math.max(0, cells - filled)) }
}

const two = (n: number) => (n < 10 ? `0${n}` : `${n}`)
// One load every 30 seconds: several open sessions each poll, and a load reads git in every repo. A
// `muster` command run in this session refreshes at once, so the panel is not behind on its own work.
const EVERY_MS = 30000

const seen = atom({ plugin: 'muster-panel', key: 'seen' } as const, { panel: null, problem: null, at: null } as Seen, {
  shape: 'seen-2',
})

// The person closed the pane. A reload runs session.start again: without this every reload would open
// the pane they had just closed.
const dismissed = atom({ plugin: 'muster-panel', key: 'isDismissed' } as const, false)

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

// A dispatch says how long it should take at the end of its description, like "(10m)": the limit in ms, or null.
const limitOf = (description: string | undefined) => {
  const m = /\((\d+)\s*m(?:in)?\)\s*$/.exec(description ?? '')

  return m === null ? null : Number(m[1]) * 60000
}

const isLive = (status: string) => status === 'running' || status === 'pending' || status === 'waiting'

// The folder `muster` answered from last: a session whose shell moved into a repo still finds its workspace.
let root: string | null = null

// A load in flight. A slow machine never gets a second one on top of the first.
let isLoading = false

const hourMinute = (ms: number) => {
  const d = new Date(ms)

  return `${two(d.getHours())}:${two(d.getMinutes())}`
}

async function ask($: EngineInterface, dir: string, id: string, isFresh: boolean): Promise<Panel | null> {
  try {
    const ran = await $.process.run(['muster', 'panel', '--json', '--session', id, '--dir', dir, ...(isFresh ? ['--fresh'] : [])], { timeoutMs: 20000 })
    if (ran.exitCode !== 0) return null

    return JSON.parse(ran.stdout) as Panel
  } catch {
    return null
  }
}

// isFresh: the session just ran a `muster` command, so the load reads everything again.
async function refresh($: EngineInterface, isFresh = false): Promise<void> {
  if (isLoading) return
  isLoading = true
  try {
    await load($, isFresh)
  } finally {
    isLoading = false
  }
}

async function load($: EngineInterface, isFresh: boolean): Promise<void> {
  const id = await $.session.id()
  let dir = root ?? (await $.session.cwd())
  let panel: Panel | null = null
  // Up to six folders above the session's own: the workspace is where project/muster.json is.
  for (let step = 0; step < 6; step++) {
    panel = await ask($, dir, id, isFresh)
    if (panel !== null) {
      root = dir
      break
    }
    const up = dir.replace(/\/[^/]+\/?$/, '')
    if (up === dir || up === '') break
    dir = up
  }
  // A load that failed keeps the last good answer on screen and says since when it has not been refreshed.
  await update($, seen, before =>
    panel !== null
      ? { panel, problem: null, at: Date.now() }
      : before.panel !== null && before.at !== null
        ? { panel: before.panel, problem: `Not refreshed since ${hourMinute(before.at)}`, at: before.at }
        : { panel: null, problem: 'No Muster workspace here, or the muster command is not installed.', at: Date.now() },
  )
  $.ui.invalidate('ui.render')
}

export const register: Register = on => {
  on('session.start', async ($, e, next) => {
    await $.command.register({ name: 'muster-panel', description: 'Show the Muster panel: the current task, what waits on you, checks, sites, repos' })
    // Opened in every session. One with no screen (claude -p, an SDK host) refuses the open: not an error here.
    if (!(await read($, dismissed))) void $.ui.open({ id: PANE, title: TITLE, columns: WIDTH }).catch(() => undefined)
    void refresh($)
    $.clock.every(EVERY_MS, () => void refresh($))

    return next(e)
  })

  // `/muster-panel` opens and refreshes; `/muster-panel close` (or off, hide) closes.
  on('command.run', { command: 'muster-panel' }, async ($, e) => {
    const word = (e.args ?? '').trim().toLowerCase()
    if (word === 'close' || word === 'off' || word === 'hide') {
      await update($, dismissed, () => true)
      await $.ui.close({ id: PANE })
      $.ui.invalidate('ui.render')

      return { text: 'Muster panel closed. /muster-panel opens it again.' }
    }
    await update($, dismissed, () => false)
    await $.ui.open({ id: PANE, title: TITLE, columns: WIDTH })
    await refresh($)
    $.ui.invalidate('ui.render')

    return { text: 'Muster panel opened. /muster-panel close closes it.' }
  })

  // The person's own close is remembered, so a reload does not open it again.
  on('ui.close', async ($, e, next) => {
    if (e.id === PANE && e.origin.kind === 'person') await update($, dismissed, () => true)
    const closed = await next(e)
    if (e.id === PANE) $.ui.invalidate('ui.render')

    return closed
  })

  // One row above the prompt whenever the panel is not on screen (closed, or the terminal is too narrow
  // to seat it): the task and what waits in short, and a button that opens the panel.
  on('ui.render', { component: 'AbovePrompt' }, async ($, e, next) => {
    const { panel } = await read($, seen)
    if (e.props.hasSurvey || panel === null) return next(e)

    const { Box, Button, Text } = $.ui.resolve(e)
    await read($, dismissed)
    let isOpen = false
    try {
      isOpen = (await $.ui.panes()).some(one => one.id === PANE && one.isPlaced)
    } catch {
      isOpen = false
    }
    if (isOpen) return next(e)

    const cur = panel.current
    const waiting = panel.waiting.length
    const room = Math.max(0, (e.props.bodyColumns ?? 80) - 48)
    const task = cur === null ? 'no open task' : cur.slug
    const label = task.length > room ? `${task.slice(0, Math.max(0, room - 1))}…` : task

    return (
      <Box width={e.props.bodyColumns} justifyContent="flex-end">
        <Text wrap="truncate-end">
          <Text color="cyan" bold>
            MUSTER{' '}
          </Text>
          {room > 8 ? <Text dimColor>{label} · </Text> : null}
          <Text color={waiting > 0 ? 'yellow' : undefined} dimColor={waiting === 0}>
            {waiting} waiting on you
          </Text>
          <Text> </Text>
        </Text>
        <Button
          key="toggle"
          hotkey="h"
          onPress={async () => {
            await update($, dismissed, () => false)
            await $.ui.open({ id: PANE, title: TITLE, columns: WIDTH })
            $.ui.invalidate('ui.render')
          }}
        >
          <Text color="cyan">[ ▸ show panel ]</Text>
        </Button>
      </Box>
    )
  })

  // A step just recorded shows at once, not at the next tick.
  on('tool.call', { tool: 'Bash' }, async ($, e, next) => {
    const ran = await next(e)
    if (typeof e.command === 'string' && /\bmuster\s/.test(e.command)) void refresh($, true)

    return ran
  })

  on('ui.render', { component: 'Pane', requestId: PANE }, async ($, e) => {
    const { Box, Button, Text } = $.ui.resolve(e)
    const { panel, problem, at } = await read($, seen)
    const width = Math.max(28, Math.min(64, e.props.bodyColumns ?? 40))
    const rule = '─'.repeat(width)
    const name = (panel?.project ?? '').toUpperCase()

    const header = (
      <Box flexDirection="column">
        <Text wrap="truncate-end">
          <Text color={MAGENTA} bold>
            ◢◤{' '}
          </Text>
          <Text color={CYAN} bold>
            MUSTER
          </Text>
          {name !== '' ? <Text color={MAGENTA}> // </Text> : null}
          {name !== '' ? <Text color={CYAN}>{cut(name, Math.max(4, width - 14))}</Text> : null}
        </Text>
        <Text color={CYAN} dimColor wrap="truncate-end">
          {rule}
        </Text>
      </Box>
    )
    // The panel's own way out, at its foot: the same button the row above the prompt shows while it is closed.
    const hide = (
      <Box justifyContent="flex-end">
        <Button
          key="close"
          role="dismiss"
          hotkey="h"
          onPress={async () => {
            await update($, dismissed, () => true)
            await $.ui.close({ id: PANE })
            $.ui.invalidate('ui.render')
          }}
        >
          <Text color={CYAN}>[ ▾ hide panel ]</Text>
        </Button>
      </Box>
    )
    if (panel === null) {
      return (
        <Box flexDirection="column">
          {header}
          <Text color={AMBER}>{problem ?? '◌ Reading the workspace…'}</Text>
          {hide}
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
    const facts = cur === null ? '' : [cur.type, cur.size, cur.risky ? 'risky' : null, cur.tool ? `by ${cur.tool}` : null].filter(Boolean).join(' · ')
    const now = Date.now()
    const tokens = agents.reduce((sum, one) => sum + (one.tokenCount ?? 0), 0)
    const running = agents.filter(one => isLive(one.status)).length
    const steps = cur === null ? null : bar(cur.done, cur.total, Math.max(10, width - 6))
    const share = cur !== null && cur.total > 0 ? Math.round((cur.done / cur.total) * 100) : 0
    const section = (title: string, count?: string, color: string = MAGENTA) => (
      <Text wrap="truncate-end">
        <Text color={color} bold>
          ▸ {title}
        </Text>
        {count !== undefined ? <Text dimColor> {count}</Text> : null}
      </Text>
    )
    const open = panel.checks.filter(row => row.gate === 'open').length

    return (
      <Box flexDirection="column">
        {header}

        <Text color={CYAN} bold wrap="truncate-end">
          CURRENT TASK
        </Text>
        {cur === null ? (
          <Text dimColor wrap="truncate-end">
            {panel.session !== null && panel.session !== undefined && (panel.tasks.length > 0 || (panel.finished ?? 0) > 0) ? 'no task in this session yet' : 'no open task · say one to your coding tool'}
          </Text>
        ) : (
          <Box flexDirection="column">
            <Text bold wrap="truncate-end">
              {cut(cur.slug, width)}
            </Text>
            {facts !== '' ? (
              <Text dimColor wrap="truncate-end">
                {facts}
              </Text>
            ) : null}
            {cur.total > 0 && steps !== null ? (
              <Box flexDirection="column">
                <Text wrap="truncate-end">
                  <Text bold>
                    {cur.done}/{cur.total}
                  </Text>
                  <Text dimColor> steps</Text>
                  <Text color={GREEN} bold>
                    {'  '}
                    {share}%
                  </Text>
                </Text>
                <Text wrap="truncate-end">
                  <Text color={GREEN}>{steps.on}</Text>
                  <Text dimColor>{steps.off}</Text>
                </Text>
              </Box>
            ) : null}
            {cur.step === null ? (
              <Text color={AMBER} wrap="truncate-end">
                no step recorded yet
              </Text>
            ) : (
              <Text wrap="truncate-end">
                <Text color={CYAN} bold>
                  ▶{' '}
                </Text>
                <Text bold>{cut(cur.step, width - 2)}</Text>
              </Text>
            )}
            {cur.step !== null ? (
              <Text color={(cur.step_age ?? 0) > 900 ? AMBER : undefined} dimColor={(cur.step_age ?? 0) <= 900} wrap="truncate-end">
                {`  recorded ${age(cur.step_age)}${(cur.step_age ?? 0) > 900 ? ' · STALE' : ''}`}
              </Text>
            ) : null}
            {cur.checklist.map(item => (
              <Text
                color={item.state === 'done' ? GREEN : item.state === 'now' ? CYAN : undefined}
                dimColor={item.state === 'todo'}
                bold={item.state === 'now'}
                wrap="truncate-end"
              >
                {`  ${item.state === 'done' ? '✔' : item.state === 'now' ? '▶' : '·'} ${cut(item.label, width - 4)}`}
              </Text>
            ))}
            {cur.budget !== null && cur.budget !== undefined && cur.minutes !== null && cur.minutes !== undefined ? (
              <Text color={cur.over_budget ? RED : undefined} dimColor={!cur.over_budget} bold={Boolean(cur.over_budget)} wrap="truncate-end">
                {`  ${cur.over_budget ? 'PAST BUDGET · ' : ''}${cur.minutes} of ${cur.budget} min${cur.rounds && cur.rounds.review + cur.rounds.fix > 0 ? ` · ${cur.rounds.review} rev, ${cur.rounds.fix} fix` : ''}`}
              </Text>
            ) : null}
            {cur.decision !== null ? (
              <Text color={/fix/i.test(cur.decision) ? RED : /notes/i.test(cur.decision) ? AMBER : GREEN} bold wrap="truncate-end">
                {`  report: ${cur.decision}`}
              </Text>
            ) : null}
          </Box>
        )}

        <Text> </Text>
        <Text wrap="truncate-end">
          <Text color={AMBER} bold>
            ▸ WAITING ON YOU{' '}
          </Text>
          <Text bold>{panel.waiting.length}</Text>
        </Text>
        {panel.waiting.length === 0 ? <Text dimColor>{'  '}nothing</Text> : null}
        {panel.waiting.slice(0, 8).map((one, index) => (
          <Text wrap="truncate-end">
            <Text color={AMBER}>
              {'  '}
              {two(index + 1)}{' '}
            </Text>
            <Text>{cut(`${one.text}${one.task !== null && one.task !== cur?.run ? `  (${one.task})` : ''}`, width - 5)}</Text>
          </Text>
        ))}
        {panel.waiting.length > 8 ? (
          <Text dimColor>
            {'  '}+ {panel.waiting.length - 8} more
          </Text>
        ) : null}

        <Text> </Text>
        {section('AGENTS', `${running} running · ${agents.length - running} ended${tokens > 0 ? ` · ${count(tokens)} tokens` : ''}`)}
        {agents.length === 0 ? <Text dimColor>{'  '}none in this session yet</Text> : null}
        {agents.map(one => {
          const limit = limitOf(one.description)
          const isOver = isLive(one.status) && limit !== null && now - one.startTime > limit

          return (
            <Box flexDirection="column">
              <Text color={isOver ? RED : isLive(one.status) ? GREEN : undefined} dimColor={!isLive(one.status)} bold={isOver} wrap="truncate-end">
                {`  ${isLive(one.status) ? '●' : '○'} ${isLive(one.status) ? clock(now - one.startTime) : one.status}${isLive(one.status) && limit !== null ? ` / ${clock(limit)}` : ''}${isOver ? ' OVER' : ''} · ${count(one.tokenCount ?? 0)}${one.model ? ` · ${one.model}` : ''}`}
              </Text>
              <Text dimColor wrap="truncate-end">{`    ${cut(`${one.type} · ${one.description}`, width - 4)}`}</Text>
            </Box>
          )
        })}

        <Text> </Text>
        {section('CHECKS', panel.checks.length > 0 ? `${open}/${panel.checks.length} gates open` : undefined)}
        {panel.checks.length === 0 ? <Text dimColor>{'  '}{cur === null ? 'no task' : 'the task names no repo yet'}</Text> : null}
        {panel.checks.map(row => (
          <Box flexDirection="column">
            <Text color={row.gate === 'open' ? GREEN : row.gate === 'closed' ? RED : AMBER} bold wrap="truncate-end">
              {`  ${row.gate === 'open' ? '✔ gate open' : row.gate === 'closed' ? '✖ gate closed' : '◌ no checks'} · ${row.repo}`}
            </Text>
            <Text dimColor wrap="truncate-end">{`    ${row.branch ?? ''}${row.commit ? ` @ ${row.commit}` : ''}${row.dirty ? ', uncommitted' : ''}`}</Text>
            <Text dimColor wrap="truncate-end">{`    ${cut(row.gate === 'open' ? `passed ${row.best}, needs ${row.need}` : `needs ${row.need}: ${row.why}`, width - 4)}`}</Text>
          </Box>
        ))}
        {cur !== null ? (
          <Text color={cur.review.ok ? GREEN : RED} bold wrap="truncate-end">
            {`  ${cur.review.ok ? '✔ review ok' : '✖ review open'}`}
          </Text>
        ) : null}
        {cur !== null ? <Text dimColor wrap="truncate-end">{`    ${cut(cur.review.text, width - 4)}`}</Text> : null}
        {cur !== null && cur.connected !== null && cur.connected !== undefined ? (
          <Text color={cur.connected.ok ? GREEN : RED} bold wrap="truncate-end">
            {`  ${cur.connected.ok ? '✔ other repos ok' : '✖ other repos open'}`}
          </Text>
        ) : null}
        {cur !== null && cur.connected !== null && cur.connected !== undefined ? <Text dimColor wrap="truncate-end">{`    ${cut(cur.connected.text, width - 4)}`}</Text> : null}

        {panel.sites.length > 0 ? <Text> </Text> : null}
        {panel.sites.length > 0 ? section('TEST SITES', `${panel.sites.length} running`) : null}
        {panel.sites.map(site => (
          <Box flexDirection="column">
            <Text color={CYAN} wrap="truncate-end">{`  ${site.address ?? '?'}`}</Text>
            <Text dimColor wrap="truncate-end">{`    ${site.task} · ${site.kind}`}</Text>
          </Box>
        ))}

        {panel.tasks.length > 0 || (panel.finished ?? 0) > 0 ? <Text> </Text> : null}
        {panel.tasks.length > 0 || (panel.finished ?? 0) > 0 ? section('OTHER TASKS', `${panel.tasks.length}`) : null}
        {panel.tasks.map(task => (
          <Text wrap="truncate-end">
            <Text bold>{`  ${cut(task.slug, 24)}`}</Text>
            <Text dimColor>{`  ${cut(`${task.tool ? `${task.tool} · ` : ''}${task.step ?? task.decision ?? 'no step yet'}`, Math.max(6, width - 28))}`}</Text>
          </Text>
        ))}
        {(panel.finished ?? 0) > 0 ? <Text dimColor wrap="truncate-end">{`  ${panel.finished} finished, not closed yet`}</Text> : null}

        <Text> </Text>
        {section('REPOS', `${panel.repos.length} · ${panel.repos.reduce((sum, repo) => sum + (repo.prs ?? 0), 0)} PRs open`)}
        {panel.repos.map(repo => {
          const isOff = Boolean(repo.uncommitted || repo.behind)
          const line = repo.cloned
            ? [
                repo.branch,
                repo.uncommitted ? `${repo.uncommitted} uncommitted` : 'clean',
                repo.base === null ? null : repo.ahead || repo.behind ? `${repo.ahead ? `${repo.ahead} ahead ` : ''}${repo.behind ? `${repo.behind} behind ` : ''}${repo.base}` : `level with ${repo.base}`,
              ]
                .filter(Boolean)
                .join(' · ')
            : 'not cloned'

          return (
            <Box flexDirection="column">
              <Text wrap="truncate-end">
                <Text color={isOff ? AMBER : GREEN}>{`  ${isOff ? '◆' : '●'} `}</Text>
                <Text bold>{cut(repo.name, width - 16)}</Text>
                {repo.prs ? <Text color={MAGENTA}>{`  ${repo.prs} open PR${repo.prs === 1 ? '' : 's'}`}</Text> : null}
              </Text>
              <Text dimColor={!isOff} color={isOff ? AMBER : undefined} wrap="truncate-end">{`    ${cut(line, width - 4)}`}</Text>
            </Box>
          )
        })}

        <Text color={CYAN} dimColor wrap="truncate-end">
          {rule}
        </Text>
        {problem !== null ? (
          <Text color={AMBER} wrap="truncate-end">
            {problem}
          </Text>
        ) : null}
        <Text dimColor wrap="truncate-end">
          {`${panel.mode} mode · sync ${at === null ? '?' : age(Math.max(0, Math.round((now - at) / 1000)))} · /muster-panel`}
        </Text>
        {hide}
      </Box>
    )
  })
}
