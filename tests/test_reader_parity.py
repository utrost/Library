"""Redistributable dictionary archives and versioned EPUB passage anchors."""
import shutil
import struct
import subprocess
import zipfile
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[1]


def test_stardict_and_reflow(tmp_path):
    if not shutil.which("node"):
        pytest.skip("Node is required for the browser reader modules")
    entry = "A crossing over water.".encode()
    file = tmp_path / "dictionary.zip"
    with zipfile.ZipFile(file, "w", zipfile.ZIP_DEFLATED) as archive:
        archive.writestr("demo.ifo", "StarDict's dict ifo file\nversion=2.4.2\nsametypesequence=m\n")
        archive.writestr("demo.idx", "Brücke".encode() + b"\0" + struct.pack(">II", 0, len(entry)))
        archive.writestr("demo.dict", entry)
    code = """
      import assert from 'node:assert/strict'
      import {readFile} from 'node:fs/promises'
      import {definition} from './reader/dictionary.mjs'
      import {excerpt,locate,validEdition,sameEdition} from './reader/passage-exchange.mjs'
      import {sentenceAt} from './reader/passage-tools.mjs'
      const arabic='الكتاب مفتوح. هذه هي الجملة الثانية.'
      const passage=sentenceAt(arabic,arabic.indexOf('هذه'),'ar')
      assert.equal(passage.text.trim(),'هذه هي الجملة الثانية.')
      assert.equal(arabic.slice(passage.start,passage.end),passage.text)
      const file=new Blob([await readFile(process.argv[1])])
      assert.equal(await definition(file,'(Bru\\u0308cke!)'),'A crossing over water.')
      assert.equal(await definition(file,'absent'),'')
      await assert.rejects(definition(new Blob(['PKbroken']),'word'))
      const s='📚\\n\\nGrüße\\t für alle.'
      assert.deepEqual(locate(s,'Grüße für alle.'),{start:4,end:s.length})
      assert.equal(locate('aaa','aa'),null)
      assert.equal(locate('A B\\nA\\tB','A B'),null)
      assert.equal(excerpt('Opening\\n\\nCross the bridge',0),'Opening')
      const a={file:'77',binding:'b'.repeat(64),bytes:250,revision:'a'.repeat(64),sha256:'c'.repeat(64)}
      assert.ok(validEdition(a));assert.ok(sameEdition(a,{...a}))
      for(const field of ['file','binding','revision','sha256','bytes'])
        assert.ok(!sameEdition(a,{...a,[field]:field==='bytes'?251:field==='file'?'78':'e'.repeat(64)}))
    """
    subprocess.run(["node", "--input-type=module", "-e", code, str(file)], cwd=ROOT, check=True)
