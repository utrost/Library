"""Create a three-page PDF with selectable passages and both kinds of link."""
from pathlib import Path
import sys
root=Path(__file__).resolve().parents[3]
sys.path.insert(0,str(next((root/'lib/Metadata/reader').glob('pypdf-*.whl'))))
from pypdf import PdfWriter, PdfReader
from pypdf.annotations import Link
from pypdf.generic import NameObject, DecodedStreamObject, DictionaryObject
p=Path(sys.argv[1])
writer=PdfWriter()
font=DictionaryObject({NameObject('/Type'):NameObject('/Font'),NameObject('/Subtype'):NameObject('/Type1'),NameObject('/BaseFont'):NameObject('/Helvetica')})
for lines in [('Reader audit first page','Jump to final page','Visit example.org','Select this ordinary passage.'),('Second page for bookmarks','A searchable lighthouse stands here.'),('Final chapter destination','This is the last page.')]:
 page=writer.add_blank_page(350,550)
 page[NameObject('/Resources')]=DictionaryObject({NameObject('/Font'):DictionaryObject({NameObject('/F'):font})})
 stream=DecodedStreamObject();stream.set_data(('BT /F 14 Tf 20 495 Td 26 TL '+ " T* ".join("("+l+") Tj" for l in lines)+' ET').encode());page[NameObject('/Contents')]=writer._add_object(stream)
writer.add_outline_item(title='Final chapter',page_number=2)
writer.add_annotation(0,Link(rect=(18,466,160,484),target_page_index=2))
writer.add_annotation(0,Link(rect=(18,439,155,458),url='https://example.org/'))
writer.write(p/'Audit.pdf')
doc=PdfReader(p/'Audit.pdf');assert len(doc.outline)==1 and len(doc.pages[0]['/Annots'])==2
