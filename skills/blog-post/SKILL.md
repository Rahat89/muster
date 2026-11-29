---
name: blog-post
description: Write or publish a post for the project's blog, with search (SEO) and AI answer engine (GEO) rules built in. Covers drafting a post from a topic, keyword or release in the project's voice, and fitting a draft someone pastes into a finished post with front matter, cover, FAQ entries, images, checked product claims and working links. Use whenever the developer wants a blog post, article, guide, how-to, release announcement or SEO piece, pastes post content "for the blog", or asks to fix, expand or re-check an existing post.
---

# Blog posts

This skill covers two jobs that end in the same place:

- **Write**: the developer gives a topic, keyword, angle or release. You research and draft the post.
- **Publish**: the developer pastes a finished draft, often with a cover image. You fit it to the site
  without rewriting their voice.

Either way the result is a post file and its cover on the post's own branch, checked and built, and
**not committed**. The developer reviews before anything is committed or pushed, and only the developer
merges.

## Before anything: whose rules apply

1. **The repo's own blog skill wins.** If the repo that holds the blog has its own skill or instructions
   for writing posts (the repo card's "Blog and documentation" section says so), use those inside that
   repo and stop reading here. This skill is for a project that has none, and it is the starting point for
   writing one.
2. **Read the blog profile**: `project/blog.md`. It holds what differs per project: where posts live, the
   front matter fields, the voice, where product claims are checked, the audiences, the options for the
   check script. If it does not exist, build it with the developer from the repo card and
   `references/blog-profile-template.md`, show it, and wait for their word before writing a post. Never
   fill a profile line with a likely value: look it up in the repo, ask, or leave it under "Not decided".

Reference files, read when the step calls for them:

- `references/voice.md`: how a post should read. Before drafting or editing prose.
- `references/post-types.md`: the seven post types with their shapes and lengths, the angle, the limits
  passage. Before outlining.
- `references/seo-geo.md`: the keyword rules and the rules for being quoted by search answer boxes and AI
  assistants. Before outlining, and again at the check.
- `references/thumbnail-brief.md`: a brief for a cover image. Only when there is no cover.

## 1. Start clean, on the post's branch

Do this before writing anything, for a new post or an update. Work in the repo that holds the blog, under
that repo's own branch and commit rules.

**Clean working tree first.** Run `git status --porcelain`. If it lists anything, stop, show the developer
the list and ask what to do with it. Do not stash, commit or discard anything on your own.

**Updating an existing post.** Find the branch it was last worked on: look for unmerged branches that
change the post's file (`git log --all --not <default branch> --format=%D -- <post file>`), and for an
open pull request on one of them. One branch: switch to it and pull. More than one: ask which. None: start
a new branch as for a new post, and set the post's "updated" date if the profile names such a field.

**New post.** If the profile names an editorial queue, pick the topic from it and follow its rules for
which entry comes next. Read the open pull requests for the blog too. If a live or in-progress post
already targets the keyword or a close variant, stop and say which post owns it: offer to extend that post
or take another topic. Then branch from the base branch the profile names, with the branch name pattern it
names (for example `blog/<slug>`).

**The protected branches are off limits.** Never commit to, merge into or push to them. A post reaches
them only through a pull request, and the developer merges it.

## 2. Gather what you need

Ask only for what is missing and cannot be looked up:

- **The content**: a topic or keyword (write), or the draft (publish).
- **The cover image**: look at it; you will describe it for the alt text. If there is none, carry on and
  write a thumbnail brief for the hand-off.
- **The date**: today, unless told otherwise.

Do not ask about tags, slug or length. Choose them and say what you chose.

## 3. Research (always for Write; for Publish, enough to check claims)

- Read the posts that already exist. Link to the related ones, and do not repeat a post: build on it or
  link to it.
- Read the documentation pages for the features involved. They have the exact labels and behaviour.
- For a release post, start from the changelog entry for that version.
- **Check every claim about the product against the product's source**, at the place the profile names,
  and at the released version, not at whatever branch is checked out. A readme can lag and round. A claim
  the code does not back is cut or corrected.
- What the product does not do yet is listed where the profile says. If a reader would expect a missing
  feature, say plainly that it is not there yet.
- Third-party prices, fees and terms: link the vendor's own page and state the date you checked.

## 4. Draft or fit the content

**Writing from scratch**, in this order:

1. **Pick the post type** from `references/post-types.md`. It sets the shape, the length and the first tag.
2. **Set the keyword and the questions** as `references/seo-geo.md` describes: one primary phrase, three
   to five secondary phrases, and the questions people ask.
3. **Write the angle**: one sentence on what the reader has wrong, cannot see, or has been doing the hard
   way. The intro should land it by its last line.
4. **Outline**: title, description, slug, the H2 headings, where the images go, the FAQ questions, and
   where the limits passage sits. Every post has one.
5. **Draft** in the project's voice (`references/voice.md`, then the profile's own voice notes, which win
   where they differ).

**Publishing someone's draft.** Keep their words. Make the house-rule changes without asking and list each
one in your report. For anything substantive (a wrong claim, a missing section, a structural problem),
make the smallest fix that is clearly right and flag it, or leave it and propose the change. If the draft
has no clear angle or no limits passage, propose one; do not write it in. Do not rewrite their prose to
your taste.

House rules, both cases, unless the profile says otherwise:

- The title follows the profile's title style. Body headings are sentence case.
- No H1 in the body when the layout shows the title as the H1.
- FAQ entries go where the profile says (front matter or the body), never both.
- No em dashes. One spelling (the profile says which).
- Images sit beside the paragraph they illustrate, with alt text that says what is shown and a caption
  that says what the reader should notice. Width and height are the file's real pixel size.
- Links to the product use the canonical addresses the profile lists.

## 5. Create the files

- **Slug**: short kebab-case from the primary keyword. It is usually the address and the file name.
- **Cover**: at the path and size the profile gives.
- **Front matter**: exactly the fields the profile lists, from the site's content schema. Quote any value
  that contains a colon followed by a space.
- **Tags**: the type first, then topics. Reuse existing tags before inventing one.
- **FAQ**: as many entries as the profile asks for, each answer standing on its own.

## 6. Check and build

Read the draft once more against these. They need judgement, so a script cannot do them:

- Does the first sentence describe the reader's situation, not the product?
- Is the angle clear by the end of the intro?
- Does the first sentence under each H2 answer the heading on its own, with its subject named?
- Would each section still make sense quoted alone?
- Is there a limits passage, and at least one named trade-off or corrected misconception?
- Is every product claim backed by the source, and every third-party number linked and dated?
- Is the primary keyword in the slug, the title, the description, the first paragraph and one H2, and
  unforced everywhere else?
- Do the FAQ answers open with a verdict, stand alone and agree with the body?
- Does the post contradict an earlier post? If a fact has changed, say so here and tell the developer
  which older post needs updating.
- Does the close give one small action the reader can take today?

Then run the check script from this skill's folder with the options the profile gives, fix every ERROR and
judge each WARN:

```
php <this skill's folder>/scripts/check-post.php <post file> --keyword "<primary keyword>" <profile options>
```

It checks title case, description length, unquoted colons, an H1 in the body, FAQ count and place, image
count, keyword placement, sections that open with a pronoun, em dashes, spelling and stock phrases. It
cannot judge voice or accuracy.

Then build the site with the repo's own build command and confirm the post's page was produced. Say which
command you ran and what it printed. If you did not run it, say so.

## 7. Hand off for review

Stop here. Do not commit or push until the developer has reviewed. Report:

- the branch, the file paths, the final title, the post type and the primary keyword
- the queue entry you took or added, if the project has a queue
- the thumbnail brief, if there was no cover
- what you changed in a supplied draft
- the product claims you checked and where, and any you cut, corrected or want confirmed
- anything left as a WARN on purpose, and why

When the developer approves: stage only the post's own files by path, commit on the post's branch in the
repo's commit format, push that branch, and open a pull request into the base branch. Leave it open. Never
merge it.
