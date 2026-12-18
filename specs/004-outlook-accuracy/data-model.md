# Data Model: 天気を使った目安の当たり外れの記録

保存先は時刻表と同じ SQLite。Entity はスキーマのための記述で、行の書き込みは `DoctrineOutlookRepository`（DBAL）が行う（003・005 と同じ）。項目を足さない（`/speckit-tasks` で作る `tasks.md` で守る）。

## outlook_stage_note（控え）

天気の取得のたびに、翌日の段階を方向ごとに 1 行。同じ日・方向の行は上書きする。日を数え終えたら消す。

| 列 | 型 | 内容 |
| --- | --- | --- |
| service_date | DATE（JST の日付） | 目安の対象の日（取得した日の翌日） |
| direction | VARCHAR(16) | `departure` / `arrival` |
| stage | VARCHAR(8) | `few` / `some` / `many` |
| scheme | VARCHAR(32) | 003 の天気の境目の指紋 |
| scale | VARCHAR(32) | 段階の境目の指紋 |

- 主キー：(service_date, direction)
- CHECK：stage は 3 つのどれか
- **持たないもの**：結果（便数・欠航）、天気の値、取得の時刻、便名
- `scheme`・`scale` は設定値の指紋で、結果を含まない（R3）。spec FR-002 の「日付・方向・段階」に足す 2 項目で、これ以外は足さない
- 取得の時刻の列は持たない（運営者が Open 1 で「保持時間を過ぎた控えも数える」を決めた、2026-12-18）
- 最大 4 行（当日分は数え待ち、翌日分、各 × 2 方向）。数え終えた日と数えられなかった日の行は、`service_date < 今日` の消去で消える

## outlook_accuracy_count（当たり外れの集計）

| 列 | 型 | 内容 |
| --- | --- | --- |
| scheme | VARCHAR(32) | 控えから引き継ぐ |
| scale | VARCHAR(32) | 控えから引き継ぐ |
| year_month | VARCHAR(7) | `YYYY-MM`（対象日 service_date（JST）の年月。数える処理を実行した日ではない） |
| direction | VARCHAR(16) | |
| stage | VARCHAR(8) | 前日に出した段階 |
| scheduled_flights | INTEGER | 予定便数の合計 |
| cancelled_flights | INTEGER | 欠航便数の合計 |
| counted_days | INTEGER | 日数 |

- 主キー：(scheme, scale, year_month, direction, stage)
- CHECK：各値は 0 以上、`cancelled_flights <= scheduled_flights`
- **持たないもの**：日付、便名、状態、天気の値
- 1 年に最大 12 月 × 2 方向 × 3 段階 × 境目の組の数。境目を変えない限り 72 行

## 状態の遷移

```text
天気の取得（3 時間ごと）
  段階が出る  → outlook_stage_note に (翌日, 方向) を上書き
  段階が出ない → (翌日, 方向) の行があれば消す

日の終わりの数え（addDay）
  控えがある  → outlook_accuracy_count に 予定・欠航・1 日を足す → 控えを消す（savepoint の中）
  控えがない  → 何も足さない（FR-003）

数えの最後
  service_date < 今日 の控えをすべて消す
```

## 既存への影響

- 既存のテーブル・列は変えない。
- `OutlookRepositoryInterface` に、控えの保存・消去と、集計の読み取りを足す。`addDay` に `bool $recordAccuracy = false` を足す（005 の `$recordDay` と同じ形。控えは Repository が日付と方向で引く）。`tests/Support/InMemoryOutlookRepository.php` も合わせて更新する。
- `purgeWeather()` は、3 テーブルを消すので、`purgeAll()` と同じく `transactional` で囲む（途中の失敗で一部だけ消えた状態を残さない）。
- `purgeWeather()`・`purgeAll()`・`DoctrineTimetableDataPurger::ENTITIES` に 2 テーブルを足す。
