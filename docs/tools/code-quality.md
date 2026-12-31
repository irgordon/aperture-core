# Code quality

- `composer lint` uses PHP_CodeSniffer with the project WordPress rules.
- `composer analyse` uses PHPStan to find type and control-flow errors.
- PHPCBF can rewrite PHP files. Limit it to approved files and review the diff.

Project rules live in `phpcs.xml.dist` and `phpstan.neon.dist`.
