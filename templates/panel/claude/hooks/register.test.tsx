import { expect, test } from 'claude-code/testing'

const PANE = {
  plugin: 'muster-panel',
  component: 'Pane',
  requestId: 'muster-panel',
  props: { title: 'MUSTER', isFocused: false, bodyColumns: 52, placement: 'dock', scroll: { offset: 0, bodyRows: 40 }, view: {} },
} as const

const PANEL = {
  project: 'acme',
  mode: 'setup',
  current: {
    run: '2026-01-02-fix-slot', slug: 'fix-slot', size: 'small', type: 'fix', risky: false, repos: ['acme-booking'],
    step: 'Making it pass', step_age: 30, tool: 'claude', done: 1, total: 2, decision: null,
    built_by: ['build-acme-booking'], review: { ok: false, text: 'no review report yet' }, connected: { ok: false, text: 'shop-site uses "slot_count"' },
    checklist: [{ label: 'Failing test', state: 'done' }, { label: 'Fix', state: 'now' }],
  },
  waiting: [{ task: '2026-01-02-fix-slot', text: 'PR 12 is open: say merge' }],
  checks: [{ repo: 'acme-booking', commit: 'abc1234', branch: 'fix/slot', dirty: false, need: 'fast', best: null, gate: 'closed', why: 'no pass is recorded at abc1234' }],
  sites: [],
  tasks: [{ run: '2026-01-01-other', slug: 'other', decision: null, step: null }],
  repos: [{ name: 'acme-booking', cloned: true, branch: 'fix/slot', uncommitted: 2, base: 'origin/main', ahead: 1, behind: 0, prs: 3 }],
}

test('the pane draws what muster panel --json printed for this session', async ($, on) => {
  const asked: string[][] = []
  on('command.register', () => ({ value: { command: 'muster-panel' } }))
  on('ui.open', () => ({ value: { isPlaced: true } }))
  on('session.start', (_, e) => ({ cwd: e.cwd }))
  on('session.id', () => ({ value: 'sess-9' }))
  on('session.cwd', () => ({ value: '/ws/repos/acme-booking' }))
  on('agent.list', () => ({ value: [] }))
  on('process.run', (_, e) => {
    asked.push([...e.argv])
    // The session's shell sits inside a repo: only the workspace folder above it answers.
    const ok = e.argv[e.argv.length - 1] === '/ws'

    return { value: { exitCode: ok ? 0 : 1, stdout: ok ? JSON.stringify(PANEL) : '', stderr: '' } }
  })

  await $.session.start({ cwd: '/ws/repos/acme-booking', surface: 'terminal', isInteractive: true })
  await new Promise(done => setTimeout(done, 50))

  expect(asked[0]).toEqual(['muster', 'panel', '--json', '--session', 'sess-9', '--dir', '/ws/repos/acme-booking'])
  const ui = await $.ui.mount({ ...PANE, surface: 'terminal' })
  expect((await ui.find({ type: 'Text', text: /^fix-slot$/ }))?.text).toBe('fix-slot')
  expect((await ui.find({ type: 'Text', text: /Making it pass/ }))?.text).toBe('▶ Making it pass')
  expect((await ui.find({ type: 'Text', text: /say merge/ }))?.text).toBe('  01 PR 12 is open: say merge')
  expect((await ui.find({ type: 'Text', text: /MUSTER/ }))?.text).toBe('◢◤ MUSTER // ACME')
  expect((await ui.find({ type: 'Text', text: /steps/ }))?.text).toBe('1/2 steps  50%')
  expect((await ui.find({ type: 'Text', text: /gate closed/ }))?.text).toBe('  ✖ gate closed · acme-booking')
  expect((await ui.find({ type: 'Text', text: /review open/ }))?.text).toBe('  ✖ review open')
  expect((await ui.find({ type: 'Text', text: /other repos open/ }))?.text).toBe('  ✖ other repos open')
  expect((await ui.find({ type: 'Text', text: /uncommitted/ }))?.text).toBe('    fix/slot · 2 uncommitted · 1 ahead origin/main')
  expect((await ui.find({ type: 'Text', text: /open PRs/ }))?.text).toBe('  ◆ acme-booking  3 open PRs')
  await ui.unmount()
})

test('with no workspace the pane says so and draws nothing else', async ($, on) => {
  on('command.register', () => ({ value: { command: 'muster-panel' } }))
  on('ui.open', () => ({ value: { isPlaced: true } }))
  on('session.start', (_, e) => ({ cwd: e.cwd }))
  on('session.id', () => ({ value: 'sess-9' }))
  on('session.cwd', () => ({ value: '/elsewhere' }))
  on('process.run', () => ({ value: { exitCode: 1, stdout: '', stderr: 'not a Muster workspace' } }))

  await $.session.start({ cwd: '/elsewhere', surface: 'terminal', isInteractive: true })
  await new Promise(done => setTimeout(done, 50))

  const ui = await $.ui.mount({ ...PANE, surface: 'terminal' })
  expect((await ui.find({ type: 'Text', text: /No Muster workspace/ }))?.text).toBe('No Muster workspace here, or the muster command is not installed.')
  expect((await ui.find({ type: 'Text', text: /MUSTER/ }))?.text).toBe('◢◤ MUSTER')
  await ui.unmount()
})

test('the pane is opened at the start of every session, whatever the session says about itself', async ($, on) => {
  let opened = 0
  on('command.register', () => ({ value: { command: 'muster-panel' } }))
  on('ui.open', () => {
    opened += 1

    return { value: { isPlaced: true } }
  })
  on('session.start', (_, e) => ({ cwd: e.cwd }))
  on('session.id', () => ({ value: 'sess-9' }))
  on('session.cwd', () => ({ value: '/ws' }))
  on('process.run', () => ({ value: { exitCode: 1, stdout: '', stderr: '' } }))

  await $.session.start({ cwd: '/ws', surface: 'terminal', isInteractive: false })
  await new Promise(done => setTimeout(done, 50))

  expect(opened).toBe(1)
})

test('a load that fails keeps the last good answer and says since when; a muster command asks for a fresh one', async ($, on) => {
  const asked: string[][] = []
  let isDown = false
  on('command.register', () => ({ value: { command: 'muster-panel' } }))
  on('ui.open', () => ({ value: { isPlaced: true } }))
  on('session.start', (_, e) => ({ cwd: e.cwd }))
  on('session.id', () => ({ value: 'sess-9' }))
  on('session.cwd', () => ({ value: '/ws' }))
  on('agent.list', () => ({ value: [] }))
  on('process.run', (_, e) => {
    asked.push([...e.argv])

    return { value: { exitCode: isDown ? 1 : 0, stdout: isDown ? '' : JSON.stringify({ ...PANEL, session: { task: null }, current: null, checks: [], finished: 2 }), stderr: '' } }
  })
  on('tool.call', () => ({ result: '' }))

  await $.session.start({ cwd: '/ws', surface: 'terminal', isInteractive: true })
  await new Promise(done => setTimeout(done, 50))
  let ui = await $.ui.mount({ ...PANE, surface: 'terminal' })
  expect((await ui.find({ type: 'Text', text: /no task in this session yet/ }))?.text).toBe('no task in this session yet')
  expect((await ui.find({ type: 'Text', text: /finished/ }))?.text).toBe('  2 finished, not closed yet')
  await ui.unmount()

  isDown = true
  await $.tool.call({ tool: 'Bash', command: 'muster step fix-slot "x"' })
  await new Promise(done => setTimeout(done, 50))
  expect(asked[asked.length - 1]).toContain('--fresh')
  ui = await $.ui.mount({ ...PANE, surface: 'terminal' })
  expect((await ui.find({ type: 'Text', text: /Not refreshed since/ }))?.text).toMatch(/^Not refreshed since \d\d:\d\d$/)
  expect((await ui.find({ type: 'Text', text: /^  other/ }))?.text).toContain('other')
  await ui.unmount()
})
