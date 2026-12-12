"""Generate sized valid PDFs off the clock; benchmark the private writer and verify the result."""
import json
import os
from pathlib import Path
import resource
import subprocess
import sys
import tempfile
import time

WRITER = Path(__file__).resolve().parents[2] / "lib/Metadata/reader/sync_pdf.py"

def fixture(path, size):
    with open(path, "wb") as file:
        file.write(b"%PDF-1.7\n")
        offsets = [0]
        def obj(i, data):
            offsets.append(file.tell())
            file.write(f"{i} 0 obj\n".encode()+data+b"\nendobj\n")
        obj(1,b"<< /Type /Catalog /Pages 2 0 R /PieceInfo << /Fixture 4 0 R >> >>")
        obj(2,b"<< /Type /Pages /Kids [3 0 R] /Count 1 >>")
        obj(3,b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>")
        offsets.append(file.tell())
        payload = size-2048
        file.write(f"4 0 obj\n<< /Length {payload} >>\nstream\n".encode())
        file.seek(payload, 1)
        file.write(b"\nendstream\nendobj\n")
        xref=file.tell()
        tail=("xref\n0 5\n0000000000 65535 f \n"+''.join(f"{off:010d} 00000 n \n" for off in offsets[1:])+
            f"trailer\n<< /Size 5 /Root 1 0 R >>\nstartxref\n{xref}\n%%EOF\n").encode()
        # Put padding before xref. Keep the EOF marker in its standard location.
        file.write(b" "*(size-len(tail)-file.tell()-1)+b"\n")
        padding_start=file.tell()
        tail=tail.replace(str(xref).encode()+b"\n%%EOF",str(padding_start).encode()+b"\n%%EOF")
        file.write(tail)
        assert file.tell()==size

def main():
    payload={"catalogue":True,"values":{"authors":["A. Author","B. Author"],"publication":"Journal",
        "publicationDate":["2017-03"],"printedIssue":["No. 064"],"coverDateEnd":["2017-04"],
        "coverDateLabel":["März–April 2017"],"seriesNumber":["67"]}}
    payload["values"]["publication"]=["Journal"]
    for mib in map(int,sys.argv[1:] or [128,512,1024,2048]):
        with tempfile.TemporaryDirectory() as tmp:
            original=Path(tmp)/"source.pdf"
            fixture(original,mib<<20)
            candidate=Path(tmp)/"candidate.pdf"
            # Measure complete staging/retention copies rather than filesystem reflinks.
            start=time.monotonic()
            for dest in [Path(tmp)/"backup.pdf",candidate]:
                subprocess.run(["cp","--sparse=never","--reflink=never",original,dest],check=True)
            t=time.monotonic()
            proc=subprocess.run([sys.executable,"-I","-B",str(WRITER),str(candidate)],
                input=json.dumps(payload),text=True,capture_output=True,check=True)
            elapsed=time.monotonic()-t
            assert json.loads(proc.stdout)["after"]==payload["values"]
            result=subprocess.check_output([sys.executable,"-I","-B",str(WRITER),str(candidate)],
                input=json.dumps(payload|{"inspect":True}),text=True)
            assert not json.loads(result)["modified"]
            print(json.dumps({"inputMiB":mib,"stagingSeconds":round(t-start,3),"writeAndVerifySeconds":round(elapsed,3),
                "childPeakKiB":resource.getrusage(resource.RUSAGE_CHILDREN).ru_maxrss,
                "temporaryBytes":candidate.stat().st_size,"retainedBytes":original.stat().st_size}),flush=True)

if __name__=="__main__":
    main()
