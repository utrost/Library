import { describe, expect, it } from 'vitest'
import { catalogueRules, fields, operators, removeRuleAt, ruleParams } from './catalogue-rules.js'

describe('catalogue filter links', () => {
  it.each([
    ['authorId','17','creator','identity',['17']],
    ['genreId','9','genreId','identity',['9']],
    ['seriesId','4','seriesId','identity',['4']],
    ['subject','Science','subject','topic',['Science']],
    ['creator','Li','creator','legacy',['Li']],
    ['publisher','Vintage','publisher','legacy',['Vintage']],
    ['publication','Vogue','publication','exact',['Vogue']],
    ['year','1999','year','exact',['1999']],
    ['classification','DDC: 567','classification','exact',['DDC: 567']],
    ['tag','Favorites','tag','exact',['Favorites']],
    ['noCreator','1','creator','blankCredit',[]],
    ['noDescription','1','description','legacy',['1']],
    ['noDate','1','year','legacy',['1']],
    ['noPublication','1','publication','legacy',['1']],
    ['coverReview','placeholder','coverReview','yes',[]],
    ['weakMetadata','filename','weakMetadata','yes',[]],
    ['workflowStatus','not-set','workflowStatus','missing',[]],
    ['workflowStatus','reading','workflowStatus','exact',['reading']],
  ])('restores legacy %s=%s as an editable condition', (key, value, field, op, values) => {
    const group = catalogueRules({ [key]:value })
    expect(group).toEqual({ match:'all', rows:[{field,op,values}] })
    const params = ruleParams(new URLSearchParams({ [key]:value }),group)
    expect([...params.keys()]).toEqual(['rules'])
    expect(catalogueRules(Object.fromEntries(params))).toEqual(group)
  })

  it('removes only the edited suggestion scope and prunes newly empty ancestors', () => {
    const subject = {field:'subject',op:'missing',values:[]}
    const language = {field:'language',op:'exact',values:['de']}
    const group = {match:'all',rows:[subject,{match:'any',rows:[language,{match:'all',rows:[subject]}]}]}
    expect(removeRuleAt(group,[1,0],subject)).toBe(false)
    expect(removeRuleAt(group,[1,1,0],subject)).toBe(true)
    expect(group.rows).toEqual([subject,{match:'any',rows:[language]}])
  })

  it('retains the original boolean meaning of historical presence flags', () => {
    const group = catalogueRules({ presence:JSON.stringify({year:'missing',genreId:'present',starred:'missing',manuallyEdited:'present'}) })
    expect(group.rows.map(({field,op}) => [field,op])).toEqual([['year','missing'],['genreId','present'],['starred','no'],['manuallyEdited','yes']])
  })

  it('preserves independent topic selections and explicit shelf scope', () => {
    const url = new URLSearchParams({subjectFilters:JSON.stringify(['Art','History']), shelf:'Books', q:'Alice', sort:'recent', view:'list', cursor:'old', page:'4'})
    const group = catalogueRules(Object.fromEntries(url))
    expect(group.rows).toEqual(['Art','History'].map(value => ({field:'subject',op:'topic',values:[value]})))
    group.match='any'
    const params = ruleParams(url,group)
    expect(Object.fromEntries(params)).toEqual({shelf:'Books',q:'Alice',sort:'recent',view:'list',rules:JSON.stringify(group)})
  })

  it('preserves independent constraints on a bookmarked Match any group', () => {
    const rules = {match:'any',rows:[{field:'subject',op:'missing',values:[]},{field:'year',op:'missing',values:[]}]}
    const url = new URLSearchParams({rules:JSON.stringify(rules),format:'pdf',q:'Art'})
    const restored = catalogueRules(Object.fromEntries(url))
    expect(restored).toEqual(rules)
    restored.rows.pop()
    const edited = ruleParams(url,restored)
    expect(edited.get('format')).toBe('pdf')
    expect(JSON.parse(edited.get('rules')).rows).toHaveLength(1)
  })
  it('clears only the rules when removing the final row of a shared view', () => {
    const params = ruleParams('share=27&sharedFolder=Books&limit=25&subject=History&page=3',{match:'all',rows:[]})
    expect(Object.fromEntries(params)).toEqual({share:'27',sharedFolder:'Books',limit:'25'})
  })

  it.each(Object.keys(fields))('offers presence and value operators for %s', field => {
    const ops = operators[fields[field][1]]
    expect(new Set(ops).size).toBe(ops.length)
    expect(ops).toContain('present')
    expect(ops).toContain('missing')
    expect(ops.length).toBeGreaterThan(2)
  })
})
