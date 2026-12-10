import {describe,expect,it} from 'vitest'
import {patternFor} from '../reader/reading-tools.mjs'

describe('reader literal Find',()=>{
    // RustReader reader-core/search.rs, word_and_case_options_respect_german_compounds_and_source_boundaries.
    const text='Öl. öl Ölfeld Rapsöl Sommer-\r\nzeit Zeit; zEiT'
    for (const [q,sensitive,input,expected] of [
        ['Öl',false,text,['Öl','öl']],['Öl',true,text,['Öl']],['Sommer',true,text,[]],
        ['Zeit',true,text,['Zeit']],['Sommerzeit',true,text,['Sommer-\r\nzeit']],
        ['C++',true,'C++17 C++ Xc++',['C++']],['a.b',false,'acb a.b',['a.b']],
        ['النهر',true,'النهر والنهر',['النهر']],['zwei Teile',false,'Zwei\n\n Teile',['Zwei\n\n Teile']],
    ]) it(q+' '+sensitive+' '+input,()=>{
        expect([...input.matchAll(patternFor(q,sensitive,true))].map(m=>m[0])).toEqual(expected)
    })
})
