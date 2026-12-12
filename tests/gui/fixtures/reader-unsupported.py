"""Add original fallback cases beside the generated reader EPUB fixtures."""
from pathlib import Path
import sys
import zipfile

directory = Path(sys.argv[1])
(directory / "Damaged.epub").write_bytes(b"Interrupted synthetic fixture")
for variant in ("Protected", "Fixed", "Mixed"):
    with zipfile.ZipFile(directory / "Reader-3.epub") as source, zipfile.ZipFile(directory / f"{variant}.epub", "w") as archive:
        for member in source.infolist():
            data = source.read(member)
            if variant == "Fixed" and member.filename == "Book/package.opf":
                data = data.replace(b"</metadata>", b'<meta property="rendition:layout">pre-paginated</meta></metadata>')
            if variant == "Mixed" and member.filename == "Book/package.opf":
                data = data.replace(b'<itemref idref="two"/>', b'<itemref idref="two" properties="rendition:layout-pre-paginated rendition:orientation-landscape"/>')
            if variant == "Mixed" and member.filename == "Book/Text/two.xhtml":
                data = data.replace(b"</head>", b'<meta name="viewport" content="width=1200,height=800"/></head>')
            archive.writestr(member, data)
        if variant == "Protected":
            archive.writestr("META-INF/encryption.xml", '<encryption xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><EncryptedData xmlns="http://www.w3.org/2001/04/xmlenc#"><CipherData><CipherReference URI="Book/Text/one.xhtml"/></CipherData></EncryptedData></encryption>')
