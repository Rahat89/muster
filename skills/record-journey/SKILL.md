---
name: record-journey
description: Record a user journey as proof that a feature works, and turn it into one film a teammate or a manager can watch. Use when a task's acceptance is a journey (several steps a user takes in a row), when the brief asks for video proof, or when the developer says "record it", "make a video", "show it working".
---

# Record a journey

A film has two jobs: it proves the feature works, and a person who was not in the task can watch it to
the end. A raw screen recording does the first and fails the second: minutes where nothing moves, no word
on what is being shown, clicks nobody can see. Most of that is decided while recording, so the rules for
the recording come first.

## Before you record

1. Write the journey down as steps a user takes, each with what the viewer should see when it worked.
   Take them from the brief's acceptance criteria, word for word where you can. Five to nine steps; a
   journey that needs more is two films.
2. Start from a fresh site: `muster env up <slug>`. Use data a real customer could have (a business name,
   a real-looking address), never "test test", "asdf" or lorem ipsum. It is on screen for the whole film.
3. Sign in before the recording starts, or keep the sign-in out of the frame. **No password, key, token or
   real person's data may be visible in any frame.** A film is shared further than a log.
4. Rehearse once without recording. Fix what breaks. A take with a fix in the middle proves nothing.

## The recording

- **One take, uninterrupted.** The journey from first step to last with no fix, no reload to recover and
  no change of test data in between. If it breaks, the take is over: say why, fix, start again. Say in the
  report how many takes it took.
- **One window.** One browser context for the whole journey, so there is one clip. A step that opens a
  new tab is followed in that tab's own clip, named in the timeline.
- **1440 by 900**, the browser's own video recording switched on for the context, headless. Never the
  developer's browser.
- **A pointer the viewer can see.** A headless recording has no cursor. Add `pointer.js` from this skill's
  folder as an init script on the context before the first page opens: it draws a pointer that follows
  the mouse and a ring on every click.
- **Pace it for a person.** Move the mouse to the thing before you click it. Wait about half a second
  after each action that changes the screen. Scroll the changed thing into view and leave it there for a
  second. Type at a readable speed.
- **Log every wait you know about.** When the script waits for something slow (a build, a generation, an
  import), note the clip time when the wait starts and ends. Those stretches are cut from the film and
  marked as cut; nothing else is.
- **Hide what is not the product**: a debug bar, a cookie banner, a development toolbar. Do not hide
  anything a customer would see.

With Playwright, for example:

```js
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, recordVideo: { dir: videoDir, size: { width: 1440, height: 900 } } })
await context.addInitScript({ path: '<this skill folder>/pointer.js' })
const t0 = Date.now()                       // the clip starts when the page is created
const page = await context.newPage()
const at = () => (Date.now() - t0) / 1000   // seconds into the clip
```

Check the clock once per project: find a moment you can see in the clip (a button turning green) and
compare its time in the clip with the time your script logged. More than half a second apart means the
captions will run early or late: correct `t0`.

## The timeline

Write `runs/<run>/video/timeline.json` while the take runs, and put the clip beside it:

```json
{
  "title": "A customer books a slot",
  "proves": "A customer can pick a free slot and gets a confirmation with the time.",
  "steps": [
    {
      "name": "Open the booking form",
      "look_for": "The form lists the free slots for today.",
      "result": "pass",
      "clip": "take.webm",
      "where": "the booking page",
      "start": 2.4,
      "end": 9.1,
      "moments": [{ "at": 3.1, "text": "The customer picks 10:00." }],
      "waits": [[4.0, 7.5]]
    }
  ],
  "comparisons": [
    {
      "title": "The 10:00 slot before and after the booking",
      "expected": "10:00 is free before the booking and struck through after it.",
      "left": { "label": "Before", "image": "before.png" },
      "right": { "label": "After", "image": "after.png" },
      "result": "match",
      "how": "Read from the list of times on the page, before and after."
    }
  ]
}
```

- `title`: the journey as a person would say it. `proves`: one sentence, what the film shows.
- `name`: what the user does. `look_for`: what the viewer should see when it worked, under 140 characters,
  in plain words. It is on screen for the whole step: it is the narration.
- `result`: `pass` or `fail`, by what was seen on screen, not by what the code returned. A failed step
  adds `"note"`: what happened instead.
- `start`, `end`: seconds into the clip. `waits`: the stretches inside the step that were only waiting.
- `where`: which site or screen the step happens on, when the journey crosses from one to another
  ("the website", "the admin", "the customer's own site"). It is shown as a label the whole step.
- `moments`: what happens at a given second, in a few words. The caption changes to it at that moment, so
  a long step is narrated as it goes. Use one for each thing the viewer must not miss.
- `comparisons`: the strongest proof a film can carry. For each thing the feature was meant to change,
  two pictures (a crop of a screenshot taken during the take: before and after, or one place and the
  other), what was expected, `match` or `differs` by what the pictures show, and how it was checked. Crop
  to the thing itself so it is readable. A comparison that differs makes the film NOT PROVEN.

Besides the logged waits, the film maker cuts any stretch of three seconds or more in which nothing on
screen changes at all. Typing, a moving pointer and a spinner count as change and are never cut.

## The film

1. `muster video <slug> check` reads the timeline and says what is missing. Fix every line.
2. `muster video <slug>` makes `runs/<run>/video/film.mp4`: a title card, the recording with a caption on
   every step, waits cut to a moment and marked with how long they were, an end card that says PROVEN or
   NOT PROVEN, the length of the real run and of the film. It also writes `poster.jpg` and `sheet.jpg`.
3. **Look at `sheet.jpg`** (one frame per step) before anyone else sees the film: every caption readable,
   the changed thing in view in each frame, nothing private on screen, no debug bar. Watch the film once
   if you can. A frame that fails any of these means a new take, not an edit.
4. `muster report <slug>` puts the film at the top of the report page.

A journey with a failed step still gets its film. It says NOT PROVEN, and it is the fastest way to show
a developer what went wrong.

## What you report

- The film's path, PROVEN or NOT PROVEN, the length of the real run and of the film, how many waits were
  cut.
- How many takes it took and why each abandoned one ended.
- That you looked at the sheet, and anything you could not check.
- When the film could not be made (no ffmpeg, no font): say "the journey film was not made" with the
  reason. The uncut take is still the proof; never call a film made when it was not.

## Rules

- The uncut take stays in the run folder next to the film. The film is for people; the take is the proof.
- Nothing is cut except waits, and every cut is marked on screen with its length.
- Never speed up, reorder or re-record a single step and splice it in.
- Never record the developer's own browser or their own sites.
