# Tasks: 天気を使った、明日以降の欠航のしやすさ

- [X] T001 天気の区分（`WindBand`・`VisibilityBand`・`WeatherCategory`・`WeatherCategoryScheme`）と境目の検証、月の判定（`MonthClosure`）。`WeatherCategorySchemeTest`・`MonthClosureTest`
- [X] T002 取得元の口（`WeatherProviderInterface`）と Open-Meteo のクライアント（運航時間の最大瞬間風速・最小視程、欠けた日は除く、失敗は応答を引用しない、`Retry-After` の上限）。`OpenMeteoWeatherProviderTest`（`MockHttpClient`。外部へのアクセスなし）
- [X] T003 保存：`outlook_weather_count`（月 × 区分 × 方向。マイグレーション `Version20261213100000`）。`addDay` が区分の集計も同じトランザクションで加算。全削除と `--weather-only` の削除。`DoctrineOutlookRepositoryTest`・`DoctrineOutlookRepositoryFileTest`
- [X] T004 数える処理：`CountClosedDays::prepareWeather()` をロックの前に呼ぶ（数えるべき日がなければ要求しない）。天気なしで数えた日をログに出す。`CountClosedDaysWeatherTest`・`PruneFlightOperationsTest`（ロックの下で呼ばないこと）
- [X] T005 予報の取得：`RefreshWeatherForecast` と `app:outlook:weather-refresh`（cron。失敗は前の分を消さない）、`WeatherForecastStore`（保持時間は設定値、境目の指紋つき）。`RefreshWeatherForecastTest`
- [X] T006 表示：`GetWeatherOutlook`（保持した区分を読むだけ。終わった月の分だけを使う。7 日）、`/outlook` の節（取得時刻、注意書き、出典）、`/about`・`/sources` の文言。`GetWeatherOutlookTest`・`OutlookPageTest`
- [X] T007 設定：`OUTLOOK_WEATHER_*`（`.env`・`.env.test`・`compose.prod.yml`・`phpunit.dist.xml`）。`app:check-deploy-config` の検証。`CheckDeployConfigCommandTest`
- [X] T008 文書：検証記録 §11.7（§11.5・§11.6 に注）、001 FR-020・021・022 の改訂、002 の FR-012・U-C・U-D、`docs/deploy.md`、README
- [X] T009 **有効にする前の確認（運営者）**：境目と運航時間（U-J）の承認。002 の T034が済んでいること。`OUTLOOK_WEATHER_ENABLED=1` を設定し、cron に `app:outlook:weather-refresh` を足す日時を、検証記録 §10 に記録する（2026-12-13 13:30 に有効化。002 T034 の集計の確認より前に、運営者の指示で実施。検証記録 §10）
