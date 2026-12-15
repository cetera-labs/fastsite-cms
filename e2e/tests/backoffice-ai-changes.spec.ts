import { test, expect, loginAsAdmin } from "./support"

// Команду, которая пишет данные, панель показывает до записи: таблицу правок, срок
// подтверждения и самое действие. Команду шлют входом cms/include/action_ai.php
// напрямую, чтобы проверка не зависела от настроенной языковой модели. Раздел не
// создаётся: просят сухой прогон, а команду в конце снимают.
test("правка из команды видна в таблице", async ({ page, errors }) => {
    await loginAsAdmin(page)

    const answer = page.locator("#ai-answer")
    await expect(answer).toBeVisible({ timeout: 15000 })

    const alias = "e2e" + Date.now()

    await page.evaluate((command: string) => {
        const panel = (window as any).Ext.getCmp("ai-answer").up("panel")
        panel.request({ action: "run", command }, panel.showAnswer)
    }, JSON.stringify({
        tool: "create_section",
        args: { parent: "default", name: "Раздел из e2e", alias, type: "materials" },
    }))

    // строки таблицы связаны с колонками по именам полей: массив их бы не наполнил
    const grid = answer.locator(".ai-changes").last()
    await expect(grid).toContainText("Название", { timeout: 20000 })
    await expect(grid).toContainText(alias)

    // поле не показывают дважды: названные поля перечень приводит один раз
    await expect(grid.locator(".x-grid-cell-inner", { hasText: "Название" })).toHaveCount(1)

    // техническую строку сухого прогона пользователю не пишут
    await expect(answer.locator(".ai-line", { hasText: "dry_run" })).toHaveCount(0)

    const label = answer.locator(".ai-actions .ai-wait").last()
    await expect(label).toContainText("осталось секунд", { timeout: 20000 })

    const left = async () => Number((await label.innerText()).match(/\d+/)?.[0] ?? 0)
    const before = await left()
    await expect(async () => expect(await left()).toBeLessThan(before)).toPass({ timeout: 10000 })

    // команду снимают: кнопки строки гаснут, а сеанс больше ничего не ждёт
    await page.getByRole("button", { name: "Отменить" }).last().click()

    const row = answer.locator(".ai-actions").last()
    await expect(row.locator(".x-btn")).toHaveCount(2)
    await expect(row.locator(".x-btn:not(.x-btn-disabled)")).toHaveCount(0)

    const pending = await page.request.get("/cms/include/action_ai.php?action=pending")
    expect((await pending.json()).pending).toBeNull()

    // ошибку поля показывают той же таблицей: команды без parent и name сервер не принимает
    await page.evaluate((command: string) => {
        const panel = (window as any).Ext.getCmp("ai-answer").up("panel")
        panel.request({ action: "run", command }, panel.showAnswer)
    }, JSON.stringify({ tool: "create_section", args: {} }))

    await expect(answer.locator(".ai-changes").last()).toContainText("Нужно указать", { timeout: 20000 })

    expect(errors, "ошибки на панели").toEqual([])
})
