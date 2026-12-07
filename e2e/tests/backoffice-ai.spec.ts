import { test, expect, loginAsAdmin } from "./support"

// ИИ-ассистент живёт в правом сайдбаре админки: Cetera.ai.Panel строит панель из
// компонентов Ext на каждой вкладке, в том числе на «Добро пожаловать». Вход —
// cms/include/action_ai.php. Ассистента включает ai_assistant=1, на dev-сайт
// настройку кладёт dev/bin/api-user.php при установке.
// Ответ модели не проверяют: он зависит от того, какая LLM настроена на сайте.
test('панель ассистента спрашивает сервер', async ({ page, errors }) => {
    await loginAsAdmin(page)

    const phrase = page.locator("#ai-phrase")
    await expect(phrase).toBeVisible({ timeout: 15000 })

    await page.getByRole("button", { name: "Какие команды доступны" }).click()
    await expect(page.locator("#ai-answer")).toContainText("find_materials", { timeout: 15000 })
    await expect(page.locator("#ai-answer")).toContainText("update_material", { timeout: 15000 })

    await phrase.fill("найди материал про выставку")
    await page.getByRole("button", { name: "Выполнить" }).click()

    // и с настроенной моделью, и без неё панель обязана показать ответ, а не зависнуть:
    // история копит сообщения, поэтому ждём, пока последним станет ответ (ai-ok / ai-bad)
    await expect(async () => {
        const last = page.locator("#ai-answer .ai-msg").last()
        const cls = (await last.getAttribute("class")) || ""
        expect(cls).toMatch(/ai-(ok|bad)/)
    }).toPass({ timeout: 60000 })
    expect(errors, "ошибки на панели").toEqual([])
})
