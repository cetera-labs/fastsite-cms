import { test, expect, loginAsAdmin } from "./support"

// Режим «Только чтение» переключают кнопкой в футере панели, но хранит его сеанс админки:
// записывающую команду отклоняет сервер, и после перезагрузки страницы режим остаётся.
// Команду шлют входом cms/include/action_ai.php напрямую, чтобы проверка не зависела от
// настроенной языковой модели.
test("режим «Только чтение» не даёт писать", async ({ page, errors }) => {
    await loginAsAdmin(page)

    const answer = page.locator("#ai-answer")
    await expect(answer).toBeVisible({ timeout: 15000 })

    // ExtJS 4 ставит метку нажатой кнопки на её обёртку .x-btn, а роль button остаётся на ссылке внутри
    const toggle = page.locator(".x-btn", { hasText: "Только чтение" })
    const alias = "e2e" + Date.now()
    const command = JSON.stringify({
        tool: "create_section",
        args: { parent: "default", name: "Раздел из e2e", alias, type: "materials" },
    })

    const run = () => page.evaluate((command: string) => {
        const panel = (window as any).Ext.getCmp("ai-answer").up("panel")
        panel.request({ action: "run", command }, panel.showAnswer)
    }, command)

    await expect(toggle).not.toHaveClass(/x-btn-pressed/)
    await toggle.click()
    await expect(answer.locator(".ai-msg", { hasText: "Только чтение" }).last()).toBeVisible({ timeout: 15000 })
    await expect(toggle).toHaveClass(/x-btn-pressed/)

    // записывающую команду сервер отклоняет: ни предпросмотра, ни кнопок подтверждения
    await run()

    await expect(answer.locator(".ai-msg", { hasText: "данные сайта не меняю" }).last()).toBeVisible({ timeout: 20000 })
    await expect(answer.locator(".ai-changes")).toHaveCount(0)
    await expect(page.locator(".ai-actions")).toHaveCount(0)

    const pending = await page.request.get("/cms/include/action_ai.php?action=pending")
    expect((await pending.json()).pending).toBeNull()

    // режим держит сеанс: после перезагрузки страницы кнопка снова нажата
    await page.reload()
    await expect(answer).toBeVisible({ timeout: 15000 })
    await expect(toggle).toHaveClass(/x-btn-pressed/)

    await toggle.click()
    await expect(toggle).not.toHaveClass(/x-btn-pressed/)

    // выключенный режим возвращает привычный ход: правку показывают и просят подтвердить
    await run()
    await expect(answer.locator(".ai-changes").last()).toContainText("Название", { timeout: 20000 })
    await expect(page.locator(".ai-actions").last()).toContainText("осталось секунд", { timeout: 20000 })

    await page.getByRole("button", { name: "Отменить" }).last().click()

    const after = await page.request.get("/cms/include/action_ai.php?action=pending")
    expect((await after.json()).pending).toBeNull()

    expect(errors, "ошибки на панели").toEqual([])
})