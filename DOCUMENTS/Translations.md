# Translating PostfixAdmin

PostfixAdmin is translated into multiple languages. The translation files can be found in `lang/postfixadmin/*.lang` with one
file per language.

`lang/postfixadmin/en.lang` is the canonical (English) source.

Each file is a PHP file (so MUST start with `<?php`, containing a list of :

```PHP
$PALANG['key'] = 'text';
```

statements. They are UTF-8 encoded (htmlentities may also be used).

## Translating

To contribute or update a translation:

- Edit the file for your language, e.g. lang/postfixadmin/de.lang.
- Untranslated strings are marked with a trailing `# XXX` comment - they still
  contain the English text. For each such line:
    - translate the text, then
    - remove the "# XXX" marker.
    - Note: If you're running Postfixadmin locally, refreshing the relevant page should show changes straight away (there is
      no caching/compilation required). If you refresh a web browser using that translation, you should see your changes
      straight away
- Submit changes for this Laravel port through its repository.

## Adding or changing strings (for developers)

Add or change labels in the canonical English file. The Laravel port uses English as a fallback for missing localized labels. Review affected Blade views and leave translation changes to the language maintainers.
