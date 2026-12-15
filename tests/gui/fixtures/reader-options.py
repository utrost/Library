'''Create original, bounded reader navigation fixtures.'''
from pathlib import Path
import struct
import sys
import zipfile
import zlib

root = Path(__file__).resolve().parents[3]
sys.path.insert(0, str(next((root / 'lib/Metadata/reader').glob('pypdf-*.whl'))))
from pypdf import PdfWriter
from pypdf.generic import DecodedStreamObject, DictionaryObject, NameObject

folder = Path(sys.argv[1])
folder.mkdir(parents=True, exist_ok=True)
writer = PdfWriter()
font = DictionaryObject({NameObject('/Type'): NameObject('/Font'), NameObject('/Subtype'): NameObject('/Type1'),
                         NameObject('/BaseFont'): NameObject('/Helvetica')})
for n in range(1, 26):
    page = writer.add_blank_page(450, 600)
    page[NameObject('/Resources')] = DictionaryObject({NameObject('/Font'): DictionaryObject({NameObject('/F'): font})})
    stream = DecodedStreamObject()
    commands = [] if n == 25 else [f'BT /F 14 Tf {x} {y} Td ({side} {y} on page {n}) Tj ET'
                                    for y in range(230, 431, 25) for side, x in [('Left',70),('Right',256)]]
    stream.set_data((' '.join(commands) if commands else '0.5 g 100 200 300 200 re f').encode())
    page[NameObject('/Contents')] = writer._add_object(stream)
writer.write(folder / 'Reader Atlas.pdf')

def png(width, height):
    def chunk(name, data):
        return struct.pack('!I', len(data)) + name + data + struct.pack('!I', zlib.crc32(name + data))
    row = b'\0' + b'\x31\x53\x79' * (width // 2) + b'\xd4\xa7\x5b' * (width - width // 2)
    return (b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('!IIBBBBB', width, height, 8, 2, 0, 0, 0))
            + chunk(b'IDAT', zlib.compress(row * height)) + chunk(b'IEND', b''))

for issue in (1, 2):
    with zipfile.ZipFile(folder / f'Reader Panels {issue}.cbz', 'w') as archive:
        archive.writestr('1.png', png(240,360))
        archive.writestr('2.png', png(640,360))
        archive.writestr('3.png', png(240,360))
        archive.writestr('ComicInfo.xml', f'<ComicInfo><Title>Reader Panels {issue}</Title><Series>Reader Panels</Series><Number>{issue}</Number></ComicInfo>')

with zipfile.ZipFile(folder / 'Reader-3.epub') as source, zipfile.ZipFile(folder / 'Reader Columns.epub', 'w') as archive:
    for member in source.infolist():
        data = source.read(member)
        if member.filename == 'Book/package.opf':
            data = data.replace(b'<dc:title>Reader 3</dc:title>', b'<dc:title>Reader Columns</dc:title>')
            data = data.replace(b'test-reader-3', b'test-reader-columns')
        if member.filename == 'Book/contents.xhtml':
            data = data.replace(b'</body>', b'<nav epub:type="page-list"><ol><li><a href="Text/two.xhtml#bridge">xii</a></li></ol></nav></body>')
        archive.writestr(member, data)
