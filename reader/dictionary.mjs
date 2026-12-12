/* SPDX-License-Identifier: AGPL-3.0-or-later */
// A user-selected dictionary stays on the device. Read only the named ZIP members.
const decoder=new TextDecoder('utf-8',{fatal:true})
const MiB=1024*1024
const wordKey=value=>value.trim().normalize('NFC').toLowerCase()
export async function collect(stream,limit) {
    const reader=stream.getReader(), chunks=[]
    let length=0
    try {
        for (;;) {
            const {value,done}=await reader.read()
            if (done) break
            length+=value.byteLength
            if (length>limit) throw new RangeError()
            chunks.push(value)
        }
    } finally { await reader.cancel();reader.releaseLock() }
    const result=new Uint8Array(length)
    let offset=0
    for (const chunk of chunks) {result.set(chunk,offset);offset+=chunk.length}
    return result
}
async function members(file) {
    const tail=new DataView(await file.slice(-65557).arrayBuffer())
    let e=tail.byteLength-22
    while(e>=0 && !(tail.getUint32(e,true)===0x06054b50 && e+22+tail.getUint16(e+20,true)===tail.byteLength)) e--
    if(e<0 || tail.getUint32(e+4,true)!==0 || tail.getUint16(e+10,true)>1024) throw Error()
    const size=tail.getUint32(e+12,true),offset=tail.getUint32(e+16,true)
    if(size>MiB || offset+size>file.size) throw Error()
    const bytes=new Uint8Array(await file.slice(offset,offset+size).arrayBuffer()), d=new DataView(bytes.buffer)
    const entries=new Map()
    for(let i=0;i<size;) {
        if(d.getUint32(i,true)!==0x02014b50) throw Error()
        const len=d.getUint16(i+28,true), name=decoder.decode(bytes.subarray(i+46,i+46+len))
        if(entries.has(name)) throw Error()
        entries.set(name,{pos:d.getUint32(i+42,true),size:d.getUint32(i+24,true),packed:d.getUint32(i+20,true),
            method:d.getUint16(i+10,true),flags:d.getUint16(i+8,true)})
        i+=46+len+d.getUint16(i+30,true)+d.getUint16(i+32,true)
        if(i>size) throw Error()
    }
    async function read(name,limit) {
        const a=entries.get(name)
        if(!a || a.size>limit || a.flags&1 || ![0,8].includes(a.method)) throw Error()
        const h=new DataView(await file.slice(a.pos,a.pos+30).arrayBuffer())
        if(h.getUint32(0,true)!==0x04034b50) throw Error()
        const start=a.pos+30+h.getUint16(26,true)+h.getUint16(28,true)
        if(start+a.packed>offset) throw Error()
        let stream=file.slice(start,start+a.packed).stream()
        if(a.method===8) stream=stream.pipeThrough(new DecompressionStream('deflate-raw'))
        const data=await collect(stream,a.size)
        if(data.length!==a.size) throw Error()
        return data
    }
    return {entries,read}
}
export async function definition(file,selection) {
    const word=wordKey(selection.replace(/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/gu,''))
    if(!word || word.length>256) return ''
    if(file.size>64*MiB) throw new RangeError()
    const magic=new Uint8Array(await file.slice(0,4).arrayBuffer())
    if(magic[0]!==80 || magic[1]!==75) {
        const result=[]
        let pending=''
        const reader=file.stream().pipeThrough(new TextDecoderStream('utf-8',{fatal:true})).getReader()
        function line(value) {
            const tab=value.indexOf('\t')
            if(tab>0 && wordKey(value.slice(0,tab))===word) result.push(value.slice(tab+1).trimEnd().replace(/\\n/g,'\n').slice(0,65536))
        }
        try {
            while(result.length<32) {
                const {value,done}=await reader.read()
                if(done) {line(pending);break}
                const parts=(pending+value).split('\n')
                pending=parts.pop()
                if(pending.length>MiB) throw new RangeError()
                for(const part of parts) {line(part);if(result.length===32) break}
            }
        } finally {await reader.cancel();reader.releaseLock()}
        return result.join('\n\n')
    }
    const zip=await members(file),ifo=[...zip.entries.keys()].find(n=>n.endsWith('.ifo'))
    if(!ifo) throw Error()
    const stem=ifo.slice(0,-4), info=decoder.decode(await zip.read(ifo,65536))
    if(/^idxoffsetbits=64\s*$/m.test(info)) throw Error()
    const types=/^sametypesequence=([a-zA-Z]+)\s*$/m.exec(info)?.[1] || ''
    const idx=await zip.read(stem+'.idx',32*MiB), d=new DataView(idx.buffer)
    for(let i=0;i<idx.length;) {
        const end=idx.indexOf(0,i)
        if(end<i || end-i>4096 || end+9>idx.length) throw Error()
        if(wordKey(decoder.decode(idx.subarray(i,end)))===word) {
            const start=d.getUint32(end+1),len=d.getUint32(end+5)
            if(len>MiB || start+len>64*MiB) throw new RangeError()
            let data
            if(zip.entries.has(stem+'.dict')) data=await zip.read(stem+'.dict',64*MiB)
            else {
                const gz=await zip.read(stem+'.dict.dz',64*MiB)
                data=await collect(new Blob([gz]).stream().pipeThrough(new DecompressionStream('gzip')),64*MiB)
            }
            if(start+len>data.length) throw Error()
            const field=data.subarray(start,start+len), fields=[]
            const bytes=new DataView(field.buffer,field.byteOffset,field.byteLength)
            let pos=0, typeIndex=0
            while(pos<field.length) {
                const type=types ? types[typeIndex++] : String.fromCharCode(field[pos++])
                if(!type || !/^[a-zA-Z]$/.test(type)) throw Error()
                let next=field.length
                const last=types && typeIndex===types.length
                if(type===type.toLowerCase()) {
                    if(!last) {next=field.indexOf(0,pos);if(next<pos) throw Error()}
                    fields.push(decoder.decode(field.subarray(pos,next)))
                    pos=next+(last?0:1)
                } else if(last) pos=next
                else {const size=bytes.getUint32(pos);pos+=4+size;if(pos>field.length) throw Error()}
            }
            return fields.join('\n')
        }
        i=end+9
    }
    return ''
}
export function localDictionary(user,language,file) {
    return new Promise((resolve,reject)=>{
        const req=indexedDB.open('library-reader-dictionaries',1)
        req.onupgradeneeded=()=>req.result.createObjectStore('files')
        req.onerror=()=>reject(req.error)
        req.onsuccess=()=>{
            const db=req.result, tx=db.transaction('files',file===undefined?'readonly':'readwrite'), store=tx.objectStore('files')
            const key=[user,language]
            const op=file===undefined?store.get(key):file===null?store.delete(key):store.put(file,key)
            tx.oncomplete=()=>{db.close();resolve(op.result)}
            tx.onabort=()=>{db.close();reject(tx.error)}
        }
    })
}
