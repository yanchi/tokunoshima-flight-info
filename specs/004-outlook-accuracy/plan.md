# Implementation Plan: 天気を使った目安の当たり外れの記録

**Branch**: `004-outlook-accuracy`（作業は docs と実装で別のブランチ） | **Date**: 2026-12-18 | **Spec**: [spec.md](spec.md)

**Input**: `specs/004-outlook-accuracy/spec.md`（2026-12-18 運営者承認。ただしバックアップ・期限・告知の文案などは、運営者の確認待ち（「前日に出した段階」は 2026-12-18 に決定済み）。research.md の Open）

## Summary

天気の取得（`app:outlook:weather-refresh`、3 時間ごと）のたびに、`/outlook` に出る**翌日**の段階（出発・到着ごと）を「控え」に残す。日の終わりに欠航を数えるとき（`CountClosedDays` → `addDay`）、その日の控えの段階の行に、予定便数・欠航便数・1 日を足し、控えを消す。数えられなかった日の控えも、同じ処理の最後に消す。結果は画面に出さず、`app:outlook:status` で運営者が見る。

新しい cron の行は足さない。既存の天気の取得と、既存の「日の終わりの数え」に相乗りする。

## Technical Context

**Language/Version**: PHP 8.4（001〜003 と同じ）

**Primary Dependencies**: Symfony 7.4、Doctrine DBAL/ORM + Migrations。**依存の追加なし**

**Storage**: 時刻表と同じ SQLite（本番はボリューム）。テーブル 2 つ：`outlook_stage_note`（控え）、`outlook_accuracy_count`（集計）。運航情報の tmpfs には何も足さない

**Testing**: PHPUnit（Unit / Integration）、PHPStan、PHP-CS-Fixer。外部へのアクセスなし（天気は 003 の `RefreshWeatherForecast` の既存の取得。テストは MockHttpClient か既存の fake を使う）。`/outlook` は変えないが、`/about`・`/sources` の告知を `AccuracySwitch` で出し分けるので、その分の Functional テストを足す

**Target Platform**: 共用 VPS の 1 コンテナ（001〜003 と同じ）

**Project Type**: Web アプリ。この機能は結果の画面を持たない（Console のみ）。告知の文言だけ画面に出る

**Constraints**: 結果を画面に出さない（FR-004）。控えは「日付・方向・段階と、境目の指紋 2 つ」だけで、結果を含まない（FR-002）。記録の失敗が集計・削除・表示を妨げない（FR-006）。ログに件数・段階の中身を出さない（例外のクラスとコードだけ）

**Scale/Scope**: 控えは最大 4 行（当日分は数え待ち、翌日分、各 × 2 方向）。集計は 年月 × 方向 × 段階 × 境目の組で、1 年に 72 行以下

## Constitution Check

`.specify/memory/constitution.md` はひな形のままなので、`CLAUDE.md` を基準にする。

| 原則 | 判定 | 備考 |
| --- | --- | --- |
| 正確性と利用許諾の優先（§2） | **差異あり（運営者が受け入れた）** | 許諾は未確認（検証記録 §11.12）。既定無効・停止・削除を備える。Complexity Tracking |
| 古い情報を現在の状況として出さない（§2） | 適合 | 画面に出さない |
| 推測で運航状況を作らない（§2） | 適合 | 実績の数と、出した段階だけを残す。外れた原因は推測しない |
| JST を日付判定の基準にする（§2） | 適合 | 「翌日」は `ServiceDate`（JST）で判定する |
| 依存の向き・Controller から Doctrine を呼ばない（§4） | 適合 | 保存は Infrastructure、記録の判断は Application。画面なし |
| cron + Console（§3） | 適合 | 既存の cron に相乗り。常駐なし |
| Doctrine ORM + Migrations（§3） | 適合 | 003・005 と同じ形（Entity はスキーマ用、書き込みは DBAL） |
| 自動公開のゲート（§7） | **差異あり（運営者決定の例外。§11.12）** | 既定無効。有効化は運営者が記録して行う |
| 不要な抽象化を避ける（§4・§11 の 8） | 適合 | 新しい Port は足さず、`OutlookRepositoryInterface` に足す。段階の再計算はせず `GetWeatherOutlook` の結果を使う |

設計（Phase 1）の後に見直した。判定は変わらない。

## 設計の要点（research.md の決定の要約）

1. **控えを取る場所**：`RefreshWeatherForecast` が予報を保存した直後に、`AccuracySwitch` が有効なときだけ、`GetWeatherOutlook` の結果（画面に出る段階そのもの）から、翌日の出発・到着の段階を取る。画面と同じ計算を使うので、「画面に出した段階」と食い違わない。段階が出ない（`null`）方向は控えない（FR-003）。
2. **足す場所**：`DoctrineOutlookRepository::addDay` の中。有効かどうかは、005 と同じく引数（`bool $recordAccuracy = false`。`CountClosedDays` が `AccuracySwitch` から渡す）で伝える。無効にした後に残った控えは、足さずに消える。003 の天気の区分、005 の日ごとの記録と同じく、集計と同じトランザクションの中で、**savepoint で囲んだ別の処理**にする。失敗しても月ごとの集計は確定する（FR-006。005 FR-007 と同じ形）。
3. **控えを消す場所**：`CountClosedDays` が日を数え終わった後に、`service_date < 今日` の控えをすべて消す（数えられなかった日も消える）。この消去は、機能が無効のときも動く。**`count()` を囲む try とは別の try に入れ**（`count()` の失敗でも消える）、`OutlookSwitch` が off のときの早い return より前に置く。sync（2 分ごと）と prune（10 分ごと）から毎回呼ばれるので、**消す行があるときだけ書く**（先に SELECT で確かめる）。本 DB への書き込みを 1 日に数百回に増やさないため。
4. **境目の区別（FR-001）**：集計の行に、003 の天気の境目の指紋（`scheme`）と、段階の境目（`OUTLOOK_STAGE_LOW_RATE`・`OUTLOOK_STAGE_HIGH_RATE` から作る文字列。`OutlookStageScale::fingerprint()` を足す）の両方を持たせ、違う行は足し合わせない。下限（`OUTLOOK_MIN_FLIGHTS`）は、段階を出すかどうかだけに効くので、指紋に含めない。
5. **有効化**：`OUTLOOK_ACCURACY_ENABLED=1`（既定は空）。**`/outlook` を出す条件（`OutlookVisibility::isVisible()`）を満たし、かつ天気の機能（`WeatherSwitch`）が有効のときだけ有効**にする。条件を満たさず `/outlook` が 404 のときに、画面に出ていない段階を控えないため。`DailyRecordSwitch` と同じ形の `AccuracySwitch`（`OutlookVisibility` に依存する）を足す。
6. **停止・削除（FR-005）**（`backups/` に残った分は手で消す）：`OutlookRepositoryInterface::purgeWeather()`（`--weather-only`）と `purgeAll()`、許諾終了時の `DoctrineTimetableDataPurger::ENTITIES` に、2 つのテーブルを足す。
7. **見るための出力（FR-004）**：`app:outlook:status` に、段階ごとの表（年月・方向・段階・日数・予定便数・欠航便数・欠航の割合）と、控えの行数（件数だけ）を足す。日ごとの結果は出さない。割合は表示するだけで、見直しの判断はしない（運営者が行う）。

### 控えの書き込みと数えの競合（tech-reviewer の指摘）

控えを書く `app:outlook:weather-refresh` は、これまで本 DB に書かなかった（予報はキャッシュのファイルに保存）。この機能で、本 DB に書く別のプロセスになり、`addDay`（sync・prune のロックの中）と書き込みがぶつかうる（00:10 JST は `10 */3` と `*/10` が重なる）。SQLite は、読み取りから書き込みへ移るときに、待たずに BUSY を返すことがある。その失敗は savepoint の外で起き、月ごとの集計も失われ、その日は取り戻せない（FR-006 違反）。

- **決定**：控えを書く部分だけ、`OperationLockInterface::runExclusively`（`CountClosedDays` と同じロック）の中で実行する。天気の取得（外部への要求）はロックの外で済ませる（`prepareWeather` と同じ考え方）。
- 控えの上書きは、`ON CONFLICT DO UPDATE`、または同じトランザクションでの delete と insert にする。
- 「翌日」は、view の `days` を添字で取らず、`ServiceDate`（JST の日付）で引く（日付をまたぐ瞬間に添字がずれないように）。
- **確認済み（2026-12-18、T001）**：本番の `tkn.db` の journal_mode は delete、アプリの接続の busy timeout は 60000 ms。詳細は [research.md](research.md) R4b。

## Project Structure

### Documentation (this feature)

```text
specs/004-outlook-accuracy/
├── spec.md
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
└── contracts/
    └── commands.md
```

### Source Code (repository root)

```text
migrations/
  Version2026XXXXXXXXXX.php          # 2 テーブルの追加（日時は実装時に付ける）
src/
  Domain/Outlook/
    OutlookStageScale.php            # fingerprint() を足す
  Application/
    DTO/StageNote.php                # 控え：日付・方向・段階・境目の 2 つの指紋
    DTO/AccuracyCount.php            # 集計の 1 行（status 用）
    Outlook/AccuracySwitch.php       # OUTLOOK_ACCURACY_ENABLED
    Outlook/CountClosedDays.php      # 数えた後に、過ぎた日の控えを消す（変更）
    Port/OutlookRepositoryInterface.php   # 控えの保存・消去、集計の読み取り（変更）
    UseCase/RefreshWeatherForecast.php    # 保存の後に、翌日の控えを残す（変更）
  Infrastructure/Persistence/Doctrine/
    Entity/OutlookStageNote.php
    Entity/OutlookAccuracyCount.php
    DoctrineOutlookRepository.php    # addDay に足す、purge に足す（変更）
    DoctrineTimetableDataPurger.php  # ENTITIES に足す（変更）
  Command/OutlookStatusCommand.php   # 段階ごとの表を足す（変更）
config/services.yaml                 # AccuracySwitch、環境変数
.env                                 # OUTLOOK_ACCURACY_ENABLED=（空）
tests/
  Unit/ … AccuracySwitch, OutlookStageScale::fingerprint
  Integration/ … Repository（控えの保存・集計・消去・purge・savepoint）
  Integration/ … RefreshWeatherForecast（控えを残す・残さない）、CountClosedDays（足す・消す）、status
templates/info/about.html.twig, sources.html.twig   # 有効のときの告知（文案は運営者の承認が要る）
docs/deploy.md                       # 有効化・停止の手順。停止では `backups/` に残った分を手で消す
```

## PR の区切り（案）

| PR | 内容 |
| --- | --- |
| 1 | 設定・テーブル・Repository・purge（まだ何も呼ばれない。本番は無効のまま） |
| 2 | 控えを残す（ロックの中）・足す・消す、status の表、告知、deploy.md（本番は無効のまま） |

どちらもマージしても本番の動作は変わらない。有効化は、運営者が検証記録に記録して行う（最初の日ごとの目安が出る前まで）。

## Complexity Tracking

| 差異 | 理由 | 緩和 |
| --- | --- | --- |
| 許諾が未確認のまま、欠航の結果を使う集計を 1 種類増やす | 運営者が受け入れた（2026-12-18。検証記録 §11.12） | 既定無効。結果は画面に出さない。`--weather-only` と許諾終了時の一括削除で消える。指摘を受けたら止めて消す |
| 控え（日付 × 方向 × 段階）は日ごとの値を一時的に持つ | 当日の結果は含まない。数え終えるまでだけ持つ（FR-002） | 数えた後に消す。数えられなかった日も次の数えで消す。最大 4 行 |
| 段階によっては 1 行が 1〜2 日分になる | 運営者への確認事項（検証記録 §11.12） | 画面に出さない（FR-004） |
