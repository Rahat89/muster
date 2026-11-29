# Search and AI answer engines

Two readers find a post before a person does: a search engine that ranks it (SEO), and an AI assistant or
answer box that quotes a passage from it (GEO, generative engine optimisation). The rules below serve
both, and none of them asks for worse writing. A rule that makes a sentence read badly is being applied
wrong.

## The keyword (SEO)

- **One primary keyword per post**: a phrase of three to five words, the way a person would type it,
  including the context word (the platform, the trade, the place).
- **One post per keyword.** Before writing, check that no live or in-progress post already targets the
  phrase or a close variant. Two posts on one keyword compete with each other.
- **Three to five secondary phrases** and the questions people actually ask. The questions become H2
  headings and FAQ entries.
- **Where the primary keyword goes**: the slug, the title, the description, the first paragraph and one
  H2. Nowhere it reads awkwardly, and never repeated to hit a count.
- **Title**: says what the reader gets. The keyword near the front when that reads naturally.
- **Description**: one plain sentence with the keyword, at the length the profile gives (140 to 165
  characters unless it says otherwise). It is the line under the title in search results, so it should
  make a person want the answer.
- **Slug**: short, kebab-case, from the keyword. It does not change after publishing.
- **Links in**: link to the related posts and to the documentation page for each feature named. Link up to
  the main guide for the topic when the project has one.
- **Links out**: for a fact that is not yours, link the primary source, not a page that repeats it.
- **Images**: alt text that says what is shown, real width and height, a file name that says what it is.
- **Structured data**: FAQ entries, the author, the published and updated dates and the cover go in the
  fields the site's layout turns into structured data. Use the fields; do not hand-write markup in a post.

## Being quoted (GEO)

An assistant lifts one paragraph and shows it without the rest. A paragraph that only makes sense in place
is never the one it picks.

- **Answer first.** Under a question heading, the first sentence answers the question in a form that can
  be quoted alone. A heading followed by a warm-up paragraph gets skipped.
- **Name the subject.** Start sections and key sentences with the thing itself, not "It", "This" or "This
  feature". The check script warns when a section opens with a pronoun.
- **Say what the product is on first mention**, in one clause, and link it. After that, use the same name
  every time.
- **Date anything that changes.** Prices, plan limits, third-party terms and "the current version" get
  "as of <month year>" or "checked on <date>".
- **Exact over vague.** Version numbers, counts and thresholds, not "recently", "many" or "a while".
- **One fact, one place, one wording.** If an older post says something that is no longer true, say so in
  the new post and flag the older one. Two posts that disagree teach an assistant not to trust either.
- **FAQ answers stand alone.** The first word is the verdict ("Yes.", "No.", "Not by itself."), then one
  or two sentences of why. Each agrees with the body.
- **Tables and lists for what is a table or a list.** A comparison in a table and steps in a numbered list
  are lifted whole; the same content in prose is not.
- **Say the limits.** What the product does not do, and when it is the wrong choice. A source that names
  its own limits is the one that gets cited for the rest.
- **Sources for claims.** A number about someone else links to their own page, with the date checked.
- **A machine-readable index**, if the site has one (for example an `llms.txt` file): check that the new
  post is included by the site's build. Note it in the profile; do not add one as part of a post.

## What not to do

- No keyword stuffing, no hidden text, no paragraphs written only for a crawler.
- No invented statistics, reviews, quotes or authors.
- No "ultimate", "best" or "number one" about the project's own product.
- No section added only to reach a word count.
