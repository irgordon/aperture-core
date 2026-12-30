# Aperture Core

**Studio v1.0.0** is a WordPress plugin for a single photography studio. Create a private client project, share proofs, freeze an approval, record manual payments and deliver matched finals by individual download or ZIP.

## Build and install

Run `python3 scripts/build.py` from the repository root. The build writes `dist/aperture-core-1.0.0.zip` and a SHA-256 checksum. The ZIP contains the 11 runtime files from [studio/](studio/) and the BSD license. WordPress loads `aperture-core/aperture.php`.

Use a clean single-site WordPress 7.2+ test installation with PHP 8.4+, InnoDB and writable private storage outside the web root. Upload the built ZIP under Plugins, activate Aperture Core and follow the [photographer's guide](docs/wiki/STUDIO-GUIDE.md). Production hosting and deployment still require verification and approval.

## Project

[Version history](CHANGELOG.md) · [Documentation](docs/README.md) · [Tests](docs/wiki/UNIT-TESTS.md) · [Roadmap](docs/product/ROADMAP.md) · [Security](docs/governance/SECURITY.md) · [License](LICENSE)
