Aether Email Builder is a Statamic add-on for writing email campaigns in the Control Panel. An editor builds a campaign from email blocks, and the add-on compiles it to email-safe HTML and a plain-text part, checks it against preflight rules, and previews it, with the sending site's header and footer added for them. It is for site teams who send newsletters and announcements and want each one to render in mail clients and carry the required footer without hand-written HTML.

This wiki holds the documentation: a walkthrough, guides to each part, troubleshooting, and the reference. The [README](https://github.com/UAMS-Web/aether-email-builder#readme) keeps an overview, the requirements and installation.

## Getting started

- [Installation (README)](https://github.com/UAMS-Web/aether-email-builder#installation): add the package to a Statamic install.
- [Walkthrough](Walkthrough.md): a first campaign, from an empty collection to a checked preview.

## Guides

- [Email sets](Email-sets.md): the blocks a campaign is built from, the image set's asset container, and turning a set off.
- [Email templates](Email-templates.md): the template registry, adding or replacing a template, and what the compiled output carries.
- [Merge tags](Merge-tags.md): the tags filled per recipient, and how a host adds one.
- [Preflight](Preflight.md): the rules checked before a send, and how a host adds its own.

## Troubleshooting

- [Troubleshooting](Troubleshooting.md): one entry per symptom, with its cause and fix.

## Reference

- [Reference](Reference.md): every setting in the add-on's config file.
- [Dispatchers](Dispatchers.md): the contract a sending service's dispatcher keeps, and the gate before it.

## Project

- [Project](Project.md): where the add-on is developed and how to report a problem.
