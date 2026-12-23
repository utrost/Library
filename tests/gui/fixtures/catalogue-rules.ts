import type { Locator } from '@playwright/test'

export async function addRule(panel: Locator, field: string, operator?: string) {
  await panel.getByRole('button', { name: 'Add filter', exact: true }).click()
  const row = panel.locator('.catalogue-rule').last()
  await row.getByRole('combobox', { name: 'Field', exact: true }).selectOption(field)
  if (operator) await row.getByRole('combobox', { name: 'Operator', exact: true }).selectOption(operator)
  return row
}

export function ruleValues(url: URL, field: string, op: string): string[] {
  const group = JSON.parse(url.searchParams.get('rules') || '{"rows":[]}')
  return group.rows.filter((row: { field: string, op: string }) => row.field === field && row.op === op)
    .flatMap((row: { values: string[] }) => row.values)
}
