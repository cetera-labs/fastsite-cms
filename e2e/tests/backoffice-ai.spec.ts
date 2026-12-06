import { test, expect, loginAsAdmin } from "./support"

// Вкладку «Добро пожаловать» панель грузит loader'ом со scripts: true, поэтому сценарий смотрит
// то, чего в HTML не видно: встроенный скрипт вкладки жив и спрашивает сервер. Ассистента
// включает ai_assistant=1, на dev-сайт его кладёт dev/bin/api-user.php при установке.
// Ответ модели не проверяют: он зависит от того, какая LLM настроена на сайте.
test('вкладка ассистента спрашивает сервер', async ({ page, errors }) => {
    await loginAsAdmin(page)

    const phrase = page.locator("#ai-phrase")
    await expect(phrase).toBeVisible({ timeout: 15000 })

    await page.getByRole("button", { name: "Какие команды доступны" }).click()
    await expect(page.locator("#ai-answer")).toContainText("find_materials")
    await expect(page.locator("#ai-answer")).toContainText("update_material")

    await phrase.fill("найди материал про выставку")
    await page.getByRole("button", { name: "Выполнить" }).click()

    // и с настроенной моделью, и без неё вкладка обязана показать сообщение, а не зависеть
    await expect(page.locator("#ai-answer .ai-msg")).toBeVisible({ timeout: 60000 })
    expect(errors, "ошибки на вкладке").toEqual([])
})
