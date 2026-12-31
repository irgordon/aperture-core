# Host Profile: x10premium Shared Hosting

Operational baseline observed from WordPress Site Health on the studio's hosting account.

## Observed Environment

- **WordPress Topology:** Single-site WordPress 7.2 installed in `/wp/` subdirectory, HTTPS active
- **Web Server & PHP:** LiteSpeed running PHP 8.4.29
- **Database:** MariaDB 10.6.20
- **Image Extensions:** GD 2.3.3 (JPEG and PNG supported); Imagick unavailable
- **Resource Limits:** 128 MiB PHP request memory (256 MiB in admin), 30-second max execution time
- **Upload Limits:** 2 MiB per-file upload limit, 8 MiB POST body limit, 20 files per request

## Operational Takeaways

- **Private storage path:** Because WordPress runs under `/wp/`, a sibling folder next to `/wp/` still sits inside the public web root. Private photo storage must sit above `public_html` in the account home directory.
- **Workstation JPEG workflow:** With GD-only image support, 128 MiB memory, and a 2 MiB file upload cap, proofs should be exported from Lightroom as sRGB JPEGs sized under 2 MiB and uploaded sequentially one file per request.
- **LiteSpeed cache:** Confirm that portal responses marked `Cache-Control: private, no-store` are not cached.
- **Entry points:** Confirm the Site Address setting and that `clients.` reaches the same installation. Proxy settings are in [cloudflare.md](cloudflare.md).
