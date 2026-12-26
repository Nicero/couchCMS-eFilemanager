# Changelog

**v1.1** 2026-12-24

- Added cache support for image previews

| Test with 30 images (localhost) | Before   | After    |
| ------------------------------- | -------- | -------- |
| Re-open image                   | 0.8 sec  | 0.36 sec |
| Re-open image after 12 hours    | 2.1 sec  | 0.4 sec  |
| Back to a folder already viewed | 0.32 sec | 0.09 sec |

If images are deleted, moved or renamed within eFilamanager thumbnails are automatically deleted. Thumbnails are not deleted if images are removed via FTP. Thumbnails are kept in `.thumbs/fm`. The content in `/fm` folder may be safely deleted as thumbs will be created next time.

---

**v1.0** 2026-12-22

- First release
