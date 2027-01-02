# Inkroom

Choose Portfolio in the Quanta installer for a fresh site. The sample
studio and its clients are fictional. The three SVG illustrations are
local. No analytics, font downloads, client scripts or external media
services are required by this theme.

## Edit the site

1. Sign in as an editor with node permissions. The strip below the main
   navigation uses Quanta's Edit and Add controls. It also links directly
   to editing Home and Work when your role permits it.
2. Change the studio name in index.html. Replace the demonstration
   address and explanatory copy in Contact before going live.
3. Set the ink, paper, accent and font variables in assets/css/inkroom.css.
   Keep link and text contrast readable against the paper colour.
4. Replace the lead artwork and its alternative text in pages/home/tpl.html.
   Change the cards in the Home and Work bodies and the matching project
   bodies. Set width and height to the dimensions of each replacement.
   For a project film, use a native video element with controls,
   playsinline, preload="none", a poster and a captions track. Include
   the transcript below it. The same layout accepts landscape photos.
5. To add a case study, make a child of Work with a unique slug, title,
   teaser and body. Copy a figure in the Work body and point its LINK
   to that slug. The work index is curated so projects can be reordered
   without republishing. New children inherit the project template.
6. Publish a child of Blog to add a dated entry to the automatic feed.
   The Services accordion works with the keyboard without JavaScript.

## Smoke check

- As a visitor, follow every header link, open a project, follow Next
  and return to Work. Verify that no editing links appear.
- As an administrator, open the page editor and add a draft blog entry.
  Publish it and check its title, teaser and detail page.
- At narrow widths, check the wrapped navigation, single-column project
  grid, keyboard focus, skip link and the contact address.
