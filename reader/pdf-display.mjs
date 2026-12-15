/* SPDX-License-Identifier: AGPL-3.0-or-later */

// Return normalized ink bounds from a small white-background preview.
export function inkBounds({data,width,height}) {
    let left=width, right=-1, top=height, bottom=-1
    for (let y=0;y<height;y++) {
        for (let x=0;x<width;x++) {
            const i=4*(y*width+x)
            if (data[i+3]<32 || Math.min(data[i],data[i+1],data[i+2])>=235) continue
            left=Math.min(left,x);right=Math.max(right,x)
            top=Math.min(top,y);bottom=Math.max(bottom,y)
        }
    }
    if (right<left || bottom<top) return null
    const l=Math.max(0,left-3)/width, r=Math.min(width,right+4)/width
    const t=Math.max(0,top-3)/height, b=Math.min(height,bottom+4)/height
    // Keep sparse pages readable and avoid magnifying a stray mark or a page number.
    if (r-l<0.25 || b-t<0.25 || (r-l>0.96 && b-t>0.96)) return null
    return [l,t,r-l,b-t]
}

export function reflowLines(content, view) {
    const [left,,right] = view
    const width=right-left
    const runs=content.items.filter(item=>item.str?.trim() && item.transform)
    const native=()=>{
        let paragraph=[]
        const paragraphs=[]
        let previous
        for (const run of runs) {
            if (previous?.hasEOL && Math.abs(run.transform[5]-previous.transform[5])>
                Math.max(2,previous.height,run.height)*1.8) {
                paragraphs.push(paragraph.join(' '))
                paragraph=[]
            }
            paragraph.push(run.str.trim())
            previous=run
        }
        if (paragraph.length) paragraphs.push(paragraph.join(' '))
        return paragraphs
    }
    if (runs.length<6 || runs.some(run=>Math.abs(run.transform[1])>1 || run.dir==='ttb')) return native()
    const lines=[]
    const sorted=[...runs].sort((a,b)=>b.transform[5]-a.transform[5] || a.transform[4]-b.transform[4])
    for (const run of sorted) {
        const y=run.transform[5]
        if (!lines.length || Math.abs(lines.at(-1).y-y)>2) lines.push({y,runs:[]})
        lines.at(-1).runs.push(run)
    }
    const rtl=runs.filter(run=>run.dir==='rtl').length>runs.length/2
    const join=items=>items.sort((a,b)=>(rtl?-1:1)*(a.transform[4]-b.transform[4])).map(item=>item.str.trim()).join(' ')
    const center=left+width/2, gap=width*0.018
    const groups=lines.map(({runs:items})=>{
        const first=items.filter(item=>item.transform[4]+item.width<center-gap)
        const second=items.filter(item=>item.transform[4]>center+gap)
        return first.length+second.length===items.length ? [first,second] : [items]
    })
    // Only reorder when several matching baselines show a gutter down the page.
    if (groups.filter(group=>group[0].length && group[1]?.length).length<3) return native()
    const result=[], a=[], b=[]
    const flush=()=>{
        for (const column of (rtl?[b,a]:[a,b])) if(column.length) result.push(column.join(' '))
        a.length=b.length=0
    }
    for (const [first,second] of groups) {
        if (!second) {flush();result.push(join(first));continue}
        if (first.length) a.push(join(first))
        if (second.length) b.push(join(second))
    }
    flush()
    return result
}
