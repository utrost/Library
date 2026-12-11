"""Generate two-page colour, protected, damaged and transfer-budget PDF fixtures."""
import sys
from pathlib import Path
src=Path(__file__).resolve().parents[2]/'lib/Metadata/reader'
sys.path.insert(0,str(next(src.glob('pypdf-*.whl'))))
from pypdf import PdfWriter
from pypdf.generic import DecodedStreamObject, NameObject
folder=Path(sys.argv[1])
folder.mkdir(exist_ok=True)
for label in ['Red','Locked','Budget','Stale','Offscreen']:
 w=PdfWriter()
 for i in range(2):
  p=w.add_blank_page(220,310)
  stream=DecodedStreamObject();stream.set_data((b' '*9300000 if label=='Budget' else b'')+(b'1 0 0' if i==0 else b'0 0 1')+b' rg 0 0 220 310 re f')
  p[NameObject('/Contents')]=w._add_object(stream)
 w.add_metadata({'/Title':'Portable '+label})
 if label=='Locked':w.encrypt('test-only')
 w.write(folder/(label+'.pdf'))
(folder/'Damaged.pdf').write_bytes(b'%PDF-1.6\ninvalid\n')
