"""File type by content (magic bytes), never by name or browser-sent type."""

IMAGES = {"image/jpeg": "jpg", "image/png": "png", "image/webp": "webp"}
DOCUMENTS = {"application/pdf": "pdf", "image/jpeg": "jpg", "image/png": "png"}


def mime(head):
    if head.startswith(b"\xff\xd8\xff"):
        return "image/jpeg"
    if head.startswith(b"\x89PNG\r\n\x1a\n"):
        return "image/png"
    if head[:4] == b"RIFF" and head[8:12] == b"WEBP":
        return "image/webp"
    if head.startswith(b"%PDF-"):
        return "application/pdf"
    return "application/octet-stream"


def of_upload(upload):
    upload.seek(0)
    head = upload.read(16)
    upload.seek(0)
    return mime(head)
