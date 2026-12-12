"""Generate original portrait, spread and mixed-flow EPUB fixtures."""
from pathlib import Path
import struct
import sys
import zipfile
import zlib

directory = Path(sys.argv[1])


def png(width, height):
    def chunk(name, data):
        return struct.pack('!I', len(data)) + name + data + struct.pack('!I', zlib.crc32(name + data))

    row = b'\0' + b'\x39\x54\x78' * (width // 2) + b'\xc6\x9a\x5e' * (width - width // 2)
    return (b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('!IIBBBBB', width, height, 8, 2, 0, 0, 0))
            + chunk(b'IDAT', zlib.compress(row * height)) + chunk(b'IEND', b''))


def page(body, viewport='', title=''):
    return (f'<html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops">'
            f'<head><title>{title}</title>{viewport}</head><body>{body}</body></html>')


flow = page(
    '<h1>Reading order</h1><p>First paragraph <a epub:type="noteref" href="#river-note">1</a></p>'
    '<table><caption>River distances</caption><thead><tr><th scope="col">Place</th>'
    '<th scope="col">Distance</th></tr></thead><tbody><tr><th scope="row">Bridge</th>'
    '<td>5 km</td></tr></tbody></table><aside epub:type="footnote" id="river-note">A dated map note.</aside>',
    title='Reading order',
)
raster_portrait = page('<img src="../Art/portrait.png" alt="Portrait illustration"/>',
                       '<meta name="viewport" content="width=240,height=360"/>')
raster_spread = page(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 720 360">'
    '<title>Illustrated river spread</title><image href="../Art/spread.png" width="720" height="360"/></svg>',
)

for variant in ('Raster-pages', 'Mixed-pages'):
    with zipfile.ZipFile(directory / 'Reader-3.epub') as source, zipfile.ZipFile(directory / f'{variant}.epub', 'w') as archive:
        for member in source.infolist():
            data = source.read(member)
            if member.filename == 'Book/package.opf':
                data = data.replace(b'<dc:title>Reader 3</dc:title>', f'<dc:title>{variant}</dc:title>'.encode())
                data = data.replace(b'test-reader-3', f'test-{variant.lower()}'.encode())
                data = data.replace(b'</manifest>',
                    b'<item id="portrait" href="Art/portrait.png" media-type="image/png"/>'
                    b'<item id="spread" href="Art/spread.png" media-type="image/png"/></manifest>')
                if variant == 'Raster-pages':
                    data = data.replace(b'</metadata>', b'<meta property="rendition:layout">pre-paginated</meta></metadata>')
                else:
                    data = data.replace(b'<itemref idref="two"/>', b'<itemref idref="two" properties="rendition:layout-pre-paginated rendition:orientation-landscape"/>')
            if member.filename == 'Book/Text/one.xhtml':
                data = (raster_portrait if variant == 'Raster-pages' else flow).encode()
            if member.filename == 'Book/Text/two.xhtml':
                data = raster_spread.encode()
            archive.writestr(member, data)
        archive.writestr('Book/Art/portrait.png', png(240, 360))
        archive.writestr('Book/Art/spread.png', png(720, 360))
