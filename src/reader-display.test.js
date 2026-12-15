/* SPDX-License-Identifier: AGPL-3.0-or-later */
import {describe,expect,it} from 'vitest'
import {inkBounds,reflowLines} from '../reader/pdf-display.mjs'
import {placeLink} from '../reader/passage-exchange.mjs'
import {remainingMinutes} from '../reader/reading-progress.mjs'

describe('reader display helpers',()=>{
    it('keeps content and padding while trimming blank margins',()=>{
        const width=100, height=100
        const data=new Uint8ClampedArray(width*height*4).fill(255)
        expect(inkBounds({data,width,height})).toBeNull()
        for(let y=20;y<80;y++) for(let x=30;x<70;x++) data[4*(y*width+x)]=0
        expect(inkBounds({data,width,height}).map(x=>Math.round(x*100))).toEqual([27,17,46,66])
    })
    it('keeps detected columns in reading order and preserves a spanning heading',()=>{
        const run=(str,x,y,width)=>({str,transform:[1,0,0,1,x,y],width,hasEOL:true})
        const items=[run('Heading',15,350,240)]
        for(const y of [300,280,260]) items.push(run('Left '+y,15,y,100),run('Right '+y,220,y,100))
        expect(reflowLines({items},[0,0,350,400])).toEqual(['Heading','Left 300 Left 280 Left 260','Right 300 Right 280 Right 260'])
    })
    it('builds a same-origin link for the current edition and EPUB offset',()=>{
        const digest='a'.repeat(64), edition={file:'4',bytes:120,sha256:digest,binding:digest,revision:digest}
        const base='https://cloud.example/apps/library/items/7/read'
        const point={kind:'epub-offset',section:3,resource:digest,offset:270}
        const url=new URL(placeLink(base,base,edition,point))
        expect(url.searchParams.get('chapter')).toBe('3')
        expect(JSON.parse(decodeURIComponent(url.hash.slice('#library-place='.length)))).toEqual({
            protocol:'library-passage',version:1,edition,point,
        })
        expect(()=>placeLink('https://outside.example',base,edition,point)).toThrow()
    })
    it('requires observed activity and progress before estimating',()=>{
        expect(remainingMinutes(29999,1,2)).toBeNull()
        expect(remainingMinutes(60000,0.01,2)).toBeNull()
        expect(remainingMinutes(90000,0.5,2)).toBe(6)
    })
})
