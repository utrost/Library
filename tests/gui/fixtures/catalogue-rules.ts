import type { Locator } from '@playwright/test'
import fields from '../../../lib/Service/catalogue-filter-fields.json' with { type: 'json' }

export async function chooseField(row: Locator, field: keyof typeof fields) {
  const picker = row.getByRole('combobox', { name: 'Field', exact: true })
  const label = fields[field][0]
  await picker.fill(label)
  await row.getByRole('option', { name: label, exact: true }).click()
}

export async function addRule(panel: Locator, field: keyof typeof fields, operator?: string) {
  await panel.getByRole('button', { name: 'Add filter', exact: true }).click()
  const row = panel.locator('.catalogue-rule').last()
  await chooseField(row, field)
  if (operator) await row.getByRole('combobox', { name: 'Operator', exact: true }).selectOption(operator)
  return row
}

export function ruleValues(url: URL, field: string, op: string): string[] {
  const group = JSON.parse(url.searchParams.get('rules') || '{"rows":[]}')
  return group.rows.filter((row: { field: string, op: string }) => row.field === field && row.op === op)
    .flatMap((row: { values: string[] }) => row.values)
}
