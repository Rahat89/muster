# Blog profile

Copy this to `project/blog.md` and fill it in with the developer. Every line is a fact about this
project's blog, with the file it was read from. A line nobody can answer yet goes under "Not decided";
it is never filled with a likely value. `muster update` never changes the filled-in file.

## Where the blog lives

- Repo:
- Post files (path pattern and file type):
- Cover images (path pattern, format, smallest width, crop sizes):
- Content schema file (the source of truth for the front matter):
- Layout file that renders a post:
- Build command, and how to confirm a post's page was built:
- Base branch for a post, and the branch name pattern:
- Protected branches (never committed to or pushed):
- Commit and pull request rules (file and section):

## Front matter

List every field with its type, whether it is required, and its limits, from the schema file.

| Field | Type | Required | Rule |
| --- | --- | --- | --- |
| | | | |

- Where FAQ entries go (front matter or the body), and how many:
- Tags already in use, type tags first:

## House rules

- Title style (Title Case or sentence case):
- Does the layout render the title as the H1:
- Spelling (American or British):
- Date, time and money formats:
- Fewest images in the body, and where images come from:
- Image markup to use:

## Voice

- Who "we" is:
- Who "you" is (the reader, and their situation):
- Two or three openings from published posts that show the voice:
- Anything this blog does differently from `references/voice.md`:

## The product

- What the product is, in the one clause used on first mention:
- Canonical links (product page, download, documentation home, changelog):
- Where product claims are checked (the repo and folder), and how to read the released version:
- Where the list of what the product does not do yet is kept:
- Where the changelog entries live:
- Where the documentation pages live:

## Audiences and planning

- Audiences, each with its problem and the page its posts link up to:
- The editorial queue, if there is one (file, fields, statuses):
- The mix rule, if there is one:

## Search and AI answer engines

- The main guide (pillar) for each topic:
- Structured data the layout produces, and from which fields:
- Machine-readable index (for example `llms.txt`), and how a new post gets into it:
- Search submission step after publishing, if any:

## Options for the check script

The options to pass to `scripts/check-post.php` for this blog, for example:

```
--faq-min 4 --faq-in frontmatter --min-images 2 --spelling us --title-case on
```

## Not decided

-
