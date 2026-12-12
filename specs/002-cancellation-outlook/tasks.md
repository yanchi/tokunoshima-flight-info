---
description: "欠航のしやすさ（過去の集計にもとづく予報）のタスク"
---

# Tasks: 欠航のしやすさ（過去の集計にもとづく予報）

**Input**: [spec.md](spec.md)、[plan.md](plan.md)、[research.md](research.md)、[data-model.md](data-model.md)、[contracts/](contracts/)、[quickstart.md](quickstart.md)

**Tests**: 含める（`CLAUDE.md` §9、§11）。テストを先に書く。テストは外部の API を呼ばない（この機能は ODPT を直接呼ばない）。架空のスナップショットには「テスト専用」と明記し、本番のパスに置かない。

## 全体の約束
- **本番のフラグ（`OUTLOOK_ENABLED`）は無効のまま。** どの PR をマージしても本番の画面は変わらない。本番での有効化と、検証記録への有効化の記録は、このタスクに含めない（運営者の作業。T034）。
- **許諾は未確認**（spec 冒頭、検証記録 §11.6）。便名・便ごとの状態・日ごとの結果を保存するコードを書かない。保存先の全項目は data-model.md のとおりとし、項目を足さない。
- 欠航の定義（`OUTLOOK_CANCELLED_STATUSES`）が空の間は、何も数えない（FR-004）。状態の値（`Cancelled` など）を、観測する前にコードや設定の既定へ書かない（CLAUDE.md §2・§11 の 6）。
- ログに、便名・状態・件数の中身を出さない。例外のクラスとコードだけを出す。
- 1つのタスクを終えるごとに `php bin/phpunit`、`vendor/bin/phpstan analyse`、`vendor/bin/php-cs-fixer fix --dry-run --diff`、`composer lint` を通す。
- 実装は、PR の前に `audit`、レビューの前に `spec-reviewer` と `tech-reviewer`（CLAUDE.md §0）。

## PR の区切り
| PR | タスク | 内容 |
| --- | --- | --- |
| 1 | T001〜T013 | 設定・保存・数え方（まだ何も呼ばれない） |
| 2 | T014〜T021 | 数える処理を削除の前に呼ぶ。`/outlook` の表示と状態の確認（User Story 1） |
| 3 | T022〜T025 | `/` との分離、社名なし、文言（User Story 2） |
| 4 | T026〜T029 | 停止と削除（User Story 3） |
| 5 | T030〜T033、T035 | 運用の文書、設定の警告、001 の改訂 |
| 6 | T039 | 止まった集計の扱い（U-I が決まってから。FR-009b） |
| — | T034、T036 | 運営者の確認（有効にする前。CLAUDE.md の文言） |
| 各 PR | T037・T038 | `audit`、`spec-reviewer`、`tech-reviewer` |

## Phase 1: Setup

- [X] T001 `.env`、`.env.test`、`config/services.yaml` に `OUTLOOK_ENABLED`（空。ちょうど `1` のときだけ有効）、`OUTLOOK_CANCELLED_STATUSES`（空）、`OUTLOOK_MIN_FLIGHTS`（200）、`OUTLOOK_STAGE_LOW_RATE` と `OUTLOOK_STAGE_HIGH_RATE`（仮の値。`.env` のコメントに「仮。運営者が承認するまで有効にしない（U-H）」と書く）を足す。`compose.prod.yml` には、`OPERATION_ALERT_ENABLED` と同じ形で、既定が空の `OUTLOOK_ENABLED` 等を足す（contracts/commands.md「設定」）
- [X] T002 [P] 確認だけ（コードの変更なし）：`config/packages/monolog.yaml` に、既存のチャンネル `operation_sync` があり、本番で全件出ることを確かめる。この機能は新しいチャンネルを作らず、これを使う（research.md R-10）。足りなければ、ここで直す
- [X] T003 [P] 既存の DB 接続（`config/packages/doctrine.yaml` の `default`）に、ロック待ち（busy timeout）の設定があるかを確かめ、結果を `research.md` の R-5 に書く。なければ、足すかどうかを `tech-reviewer` に諮る（書き込みの重なり）

## Phase 2: Foundational（保存と数え方。すべての前提）

### テスト
- [X] T004 [P] `tests/Unit/Domain/Outlook/CancellationDefinitionTest.php`：`OUTLOOK_CANCELLED_STATUSES` が空のとき、どの状態も欠航と数えない。値の前後の空白を除く。`OperationStatus` にない値は拒否する（設定の誤りを、無効として扱う）。状態なし（null）は欠航と数えない
- [X] T005 [P] `tests/Unit/Domain/Outlook/OutlookStageScaleTest.php`：境目ちょうど、母数が `OUTLOOK_MIN_FLIGHTS` 未満なら段階を返さない（`null`）、欠航 0 件は「少ない」、境目の設定が不正（低 ≥ 高、範囲外）なら無効として扱う。割合（％）の値を、表示用に返さない
- [X] T006 [P] `tests/Unit/Application/Outlook/DayOutcomeCounterTest.php`（架空のスナップショットは**テスト専用**と明記）：研究 R-2 の全条件 —(1) 運航日が今日より前、(2) 運航が 1 件以上、(3) 最後の取得日時が、その日の運航の最も遅い予定時刻以後（日本時間）。満たさない方向は数えない。方向ごとに独立して判定する。コードシェアの便名が複数でも 1 件と数える。予定時刻が欠けた運航は、時刻の判定から外す
- [X] T007 [P] `tests/Integration/Infrastructure/Persistence/Doctrine/DoctrineOutlookRepositoryTest.php`：加算（日の値を書き換えない）、`cancelled_flights ≤ scheduled_flights` を破る加算を拒否する、`last_counted_date` より後の日だけを数える、加算と `outlook_state` の更新が 1 トランザクション（途中で失敗したら両方とも戻る）、同じ日を 2 回呼んでも加算は 1 回、古い日は数えない、全削除が 2 回目も失敗しない
- [X] T008 [P] `tests/Integration/Infrastructure/Persistence/Operation/SqliteOperationStoreClosedTest.php`：`findClosedSnapshots()` は、運航日が今日より前のスナップショットだけを返す。今日のものは返さない。何も書かない（読み取りだけ）

### 実装
- [X] T009 `src/Domain/Outlook/CancellationDefinition.php`、`OutlookStage.php`（少ない／ややある／多い）、`OutlookStageScale.php`、`CalendarMonthSummary.php` を作る（plan.md の構成。T004・T005 を通す）。`OutlookStageScale` は差し替え可能な部分で、割合を返さず、実数から段階を決める（spec の Assumptions）
- [X] T010 `src/Infrastructure/Persistence/Doctrine/Entity/OutlookMonthlyCount.php` と `OutlookState.php`、`migrations/` に、実装の日時で名前を付けたマイグレーション（既存の `VersionYYYYMMDDHHMMSS.php` と同じ形）を作る。項目は data-model.md のとおり：
  - `outlook_monthly_count`：`year_month`（文字列 `YYYY-MM`、主キーの一部）、`direction`（`departure`／`arrival`、主キーの一部）、`scheduled_flights`（整数 ≥ 0）、`cancelled_flights`（整数 ≥ 0。`cancelled_flights ≤ scheduled_flights`）、`counted_days`（整数 ≥ 0）
  - `outlook_state`：`id`（整数。常に 1）、`last_counted_date`（日付または null）、`started_on`（日付または null）
  - 便名・状態・日ごとの結果の項目を足さない
- [X] T011 `src/Application/Port/OutlookRepositoryInterface.php` と `src/Infrastructure/Persistence/Doctrine/DoctrineOutlookRepository.php`：加算と状態の更新を 1 トランザクションで行う（T007 を通す）。全削除
- [X] T012 `src/Application/Port/OperationStoreInterface.php` に `findClosedSnapshots(ServiceDate $today): list<OperationSnapshot>` を足し、`SqliteOperationStore.php` に実装する（読み取りだけ。T008 を通す）。001 の `prune()`・`replace()` は変えない
- [X] T013 `src/Application/Outlook/OutlookSwitch.php`（`OperationSwitch` と同じ形：ちょうど `1` のときだけ有効）と `DayOutcomeCounter.php` を作る（T006 を通す）。`config/services.yaml` に配線する

## Phase 3: User Story 1 - 先の予定の目安として、欠航のしやすさを見る (Priority: P1)

**Goal**: 日付が変わった直後に過ぎた日を数え、`/outlook` に表示する（前半：数える、後半は Phase 4）。

**Independent Test**: テスト専用のスナップショットで、数えた結果が `app:outlook:status` に出る。削除は実行される。

### テスト
- [X] T014 [P] [US1] `tests/Unit/Application/Outlook/CountClosedDaysTest.php`：機能が無効なら何もしない。欠航の定義が空なら何もしない。有効なら、過ぎた日の方向ごとの結果を加算する。例外が出ても握りつぶさず、`false` を返し、例外のクラスとコードだけをログに出す（便の中身を出さない）
- [X] T015 [P] [US1] `tests/Integration/Command/OutlookCommandsTest.php`（旧名 PruneOperationCommandOutlookTest。sync 経由の確認も含む）：(1) 数えてから削除する、(2) 数える処理が失敗しても、運航情報の削除は実行される（FR-014）、(3) 終了コードは削除の成否だけで決まる、(4) 機能が無効のときの動作は 001 から変わらない（既存の `PruneOperationCommand` のテストを壊さない）、(5) 2 回続けて実行しても加算は 1 回
- [X] T016 [P] [US1] `tests/Unit/Application/UseCase/GetOutlookTest.php`：月は「最後に数えた日」が月末日以降になってから足す（暦が翌月に入っただけでは足さない。進行中の月は足さない。FR-006a）。足した月のうち最も新しいものを返す。同じ暦の月を、年をまたいで足す。母数が `OUTLOOK_MIN_FLIGHTS` 未満なら実数も段階も出さない（SC-003）。集計期間は数えた年の一覧（範囲の表記にしない）と数えた日数。機能が無効なら `null`
- [X] T017 [P] [US1] `tests/Functional/OutlookPageTest.php`（「無効のとき 404」は `OutlookDisabledTest`）：進行中の月が出ない。「○年○月分までを集計」・集計の元・「確定した運航状況ではありません」が出る。「最後に数えた日」が出ない。有効のとき `/outlook` が 200。無効のとき 404。「欠航 ○ 便／予定 ○ 便」と段階の語が出る。下限未満のセルに「集計がまだ足りません」が出て、数字は出ない。％の表記が出ない。予報・目安・確定した運航状況ではない旨・「応答が得られなかった日は数えていません」・公式サイトでの確認の案内（CLAUDE.md §6 の文言）が出る。`Cache-Control: no-store, private`

### 実装
- [X] T018 [US1] `src/Application/Outlook/CountClosedDays.php`：機能が有効で欠航の定義が空でないときだけ、`findClosedSnapshots()` の結果を `DayOutcomeCounter` に通し、加算する。**読み取りと加算は、削除と同じ運航情報の排他ロックの中で行う**（同期が割り込まないように。research.md R-1「Lock」）。ロックは呼び出し側の `PruneFlightOperations` が取るので、`CountClosedDays` 自身は取らない。T014 を通す。ロックの中で呼ばれることは、`PruneFlightOperationsTest` で確かめる
- [X] T019 [US1] `src/Application/UseCase/PruneFlightOperations.php` を変更（`app:operation:prune` と `app:operation:sync` の両方が通る）：削除の**前に**、同じロックの中で `CountClosedDays` を呼び、結果にかかわらず削除を実行する。`PruneOperationCommand` は変えない。終了コードは削除の成否だけ（T015 を通す。contracts/commands.md）。`PruneFlightOperations` の削除の処理は変えない
- [X] T020 [US1] `src/Application/UseCase/GetOutlook.php`（T016 を通す）と `src/Presentation/Controller/OutlookController.php`、`templates/outlook/index.html.twig`（contracts/ui.md のとおり。段階は語とアイコンで示し、色だけで区別しない。表は見出しセルを持つ）。T017 を通す
- [X] T021 [US1] `src/Command/OutlookStatusCommand.php`（`app:outlook:status`。読み取りだけ。有効・無効、欠航の定義が入っているか、最後に数えた日、集計を始めた日、年月 × 方向の数えた日数・予定便数・欠航便数。便名・状態・日ごとの結果は出さない）と、そのテスト（`tests/Integration/Command/OutlookCommandsTest.php` の中）

## Phase 4: User Story 2 - 当日の運航状況と混同しない (Priority: P1)

**Goal**: 集計の値が `/` の運航状況に混ざらず、画面に社名が出ない。

**Independent Test**: `/` に集計の値がなく、リンクの有無だけが機能の状態で変わる。

- [X] T022 [P] [US2] `tests/Functional/OutlookIsolatedFromBoardTest.php`：`/`・`/flights` に、集計の値（実数・段階）が出ない。有効のとき `/` に `/outlook` へのリンクが 1 つだけ出る。無効のとき、リンクが出ず、`/`・`/flights` の表示が、機能が存在しない場合と変わらない（SC-006）。「欠航予定」「欠航の見込み」の語が `/outlook` に出ない。集計を返すルートが `/outlook` 以外にない（API・ダウンロード・JSON の応答がない。FR-011。ルートの一覧で確かめる）
- [X] T023 [P] [US2] 社名（日本航空・JAL）と便名が `/outlook` に出ない。確認は `tests/Functional/OutlookPageTest.php`（`testNamesNoAirlineAndNoFlight`）が行う（既存の `NoAirlineNameTest` は、無効のとき 404 になる `/outlook` を対象にできないため変えない）
- [X] T024 [US2] `templates/` の `/` に、有効のときだけ `/outlook` へのリンクを足す（運航状況の欄の外。社名なし）。T022 を通す
- [X] T025 [P] [US2] `/about`・`/sources` に、集計は元のデータを復元できない形で保存すること・予報であることを、有効のときだけ書く（社名なし。文言は運営者が確認する。`templates/` の既存の運航状況の文言の出し分けと同じ形）。`tests/Functional/OutlookDisabledTest.php`（`testOutlookIsNotFoundAndNoPageLinksToIt`・`testInfoPagesDescribeTheCountsOnlyWhileEnabled`）に、無効のとき従来の文言のままであることと、有効のときの文言を足す

## Phase 5: User Story 3 - 運営者が集計を止める・消す (Priority: P2)

**Goal**: 止める（設定を空にする）と、数えない・表示しない。全削除できる。

**Independent Test**: `OUTLOOK_ENABLED` を空にして `/outlook` が消え、`app:outlook:purge` で 0 件になる。

- [X] T026 [P] [US3] `tests/Unit/Command/PurgeOutlookCommandTest.php` と `tests/Integration/Command/OutlookCommandsTest.php`（purge の部分）、`tests/Integration/Infrastructure/Persistence/Doctrine/DoctrineOutlookRepositoryFileTest.php`（ファイルにバイトが残らない）：集計と `outlook_state` が全部消える。機能が無効でも実行できる。2 回目も失敗しない。削除した行数を出す。便名や集計の中身をログに出さない
- [X] T027 [US3] `src/Application/UseCase/PurgeOutlook.php` と `src/Command/PurgeOutlookCommand.php`（`app:outlook:purge`。contracts/commands.md）。T026 を通す
- [X] T028 [P] [US3] `tests/Functional/OutlookDisabledTest.php`（「prune が数えない」は `tests/Integration/Command/OutlookCommandsTest.php`）：無効にした直後に、`/outlook` が 404、`/` のリンクが消える、`app:operation:prune` が数えない、001 の運航状況と時刻表の表示が変わらない（SC-004・SC-007）
- [X] T029 [US3] `PurgeTimetableDataCommand`（許諾終了時の一括削除）が `app:outlook:purge` を案内するか呼ぶように、`src/Command/PurgeTimetableDataCommand.php` と `docs/data-source-verification.md` §2「許諾終了時の削除」の手順に加える（001 FR-022 と、改訂後の文面に合わせる）。既存のテストを壊さない

## Phase 6: 運用・文書・仕上げ

- [X] T030 `docs/deploy.md` に「欠航のしやすさの有効化と停止」を足す：`.env.production` の `OUTLOOK_*`、有効にする前の確認（T034）、停止の手順（空にして `dc up -d`）、全削除（`app:outlook:purge`）、ログの見方（`app:outlook:status`）。cron の行は足さない（既存の `app:operation:prune` を使う）。**日付が変わった直後の 00:00 の `app:operation:prune` が、cron の `flock -n` で飛ぶと、前日分が数えられない危険**（research.md R-1）と、飛んだ日は数えないことを書く
- [X] T031 [P] `README.md` に、手元で確かめる方法（quickstart.md の手順 2〜6）を書く
- [X] T032 [P] `src/Command/CheckDeployConfigCommand.php`（デプロイ前の設定チェック）に、`OUTLOOK_ENABLED=1` なのに `OUTLOOK_CANCELLED_STATUSES` が空、または段階の境目と下限（`OUTLOOK_MIN_FLIGHTS`）が不正、の場合にデプロイ前のチェックを失敗にする（無効の設定を有効と思い込まないため）。運航状況（`OPERATION_STATUS_ENABLED`）が有効でないときは、警告だけにする（001 の緊急停止の手順で、起動時のチェックが失敗してサイト全体が止まらないように。失敗と重なるときも警告は出す）。テストを足す
- [X] T033 quickstart.md の自動テストと手順 1〜4・6 を通し、食い違いがあれば quickstart.md を直す。SC-001（保存先に便名・状態・日ごとの結果が 0 件）を、テーブルの全項目を見て確かめ、`docs/data-source-verification.md` に書く

## 有効にする前の確認（運営者。コードのタスクではなく、PR の完了の条件にしない）

- [ ] T034 次を済ませ、検証記録 §10 に有効化を記録してから、`OUTLOOK_ENABLED=1` を本番に設定する：
  - 欠航の状態値を観測し、欠航の定義（`OUTLOOK_CANCELLED_STATUSES`）を決めて記録する（U-1。001 の T042）
  - 3 段階の境目（U-H）を承認する
  - quickstart.md の手順 5（実データで、最後の便の予定時刻と取得日時が R-2 の条件を満たすこと）
  - バックアップに集計を含めてよいか（U-B）
  - 001 の改訂（T035）が済んでいる
  - **U-I（001 は有効なまま、数える処理だけが止まったときの扱い。止まったと見なす期間と、注記か非表示か）を決め、T039 の実装がマージ済みであること。決めないまま有効にしない**（CLAUDE.md §8。決めた内容を検証記録 §10 に記録する）
  - `/about`・`/sources` の追加文言（T025）を運営者が確認する。仮の段階の境目（0.02 / 0.05）は、T034 の承認までは仮のままで、設定として通る（`app:check-deploy-config` が見るのは値の妥当性だけ）
  - `OPERATION_STATUS_ENABLED=1` であること（`/outlook` は 001 が無効のとき出ない。`app:check-deploy-config` は警告だけを出す）
  - 本番で最初の日付の切り替わりの後に、前日が数えられたことを、ログと `app:outlook:status` で確かめる（数えた日数が 1 日増えること。数えられなかったときは、research.md R-1 の Mitigation の (3) を検討する）
  - 天気を使う表示（案D）は実装されていない（FR-012）ことを確かめる
  - **CLAUDE.md §7 のゲート（許諾が確認されるまで有効化しない）の例外**として、有効化を検証記録 §10 に記録する（日時・運営者の決定・T036 の結果）
  - **許諾は未確認のまま**。ODPT から指摘を受けたとき、または問い合わせへの回答が否定的なときは（回答がないときは続ける。§11.6）、`OUTLOOK_ENABLED` を空にして `app:outlook:purge` を実行する（検証記録 §11.6）

## 001 の改訂

- [X] T035 `specs/001-flight-operation-status/spec.md` の FR-020・FR-021・FR-022 を、research.md R-7 のとおり改訂する（運航情報そのものは当日分だけ。002 の集計だけが例外。許諾終了時の一括削除に集計と最後に数えた日を含める）。`docs/data-source-verification.md` §9 の M1 に、集計の保存は許諾が未確認で、§11.6 に従うという注を足す。この改訂は T034 の前に行い、PR 5 で出す
- [ ] T036 `CLAUDE.md` に、次の 2 点の一文を足すかを、運営者に確認する（CLAUDE.md は運営者の文書。確認なしで変えない）：(1) §5（データモデル）または `docs/` の運航の説明に、「集計の保存は例外」。(2) §7（実装前ゲート）に、「欠航のしやすさは、運営者決定（2026-12-12、`docs/data-source-verification.md` §11.6）により、許諾が未確認のまま進める例外」。足さない場合は、足さない旨を検証記録 §11.6 に書く

## 止まった集計の扱い（U-I が決まってから）

- [ ] T039 FR-009b の実装。運営者が U-I を決めた後に行う（値と動作は、決まるまで書かない）。
  - `OUTLOOK_STALE_AFTER_DAYS`（仮の名前。止まったと見なす期間。空のときの扱いも運営者が決める）を設定値にする。設定が不正なときは、`/outlook` を表示しない（`OutlookVisibility` に足す）
  - 「最後に数えた日」から期間を超えたとき、`/outlook` に注記を出す、または表示を止める（運営者が選ぶ）。注記の文言に社名を書かない。「最後に数えた日」そのものは画面に出さない（FR-006a）。注記は、期間を超えたかどうかだけを示す
  - テスト：期間内は表示が変わらない。期間を超えたら注記または非表示になる（ちょうど期間の日数のときと、設定が空のときの扱いは、U-I の決定どおり）。設定が不正なら非表示。001 が無効のときは、これまでどおり非表示。足す先：`tests/Unit/Application/UseCase/GetOutlookTest.php`（判定。「最後に数えた日」がないときを含む）、`tests/Unit/Application/Outlook/OutlookVisibilityTest.php`（設定の不正）、`tests/Functional/OutlookPageTest.php`（注記の文言）、`tests/Functional/OutlookDisabledTest.php`・`tests/Functional/OutlookIsolatedFromBoardTest.php`（非表示のとき、`/outlook` が 404、`/` のリンクと `/about`・`/sources` の文言が出ない）、`tests/Unit/Command/CheckDeployConfigCommandTest.php`（設定の妥当性）。判定のための DB の読み取りが失敗したときも `/` が影響を受けないことを確かめる
  - `app:check-deploy-config` に、設定の妥当性を足す。`docs/deploy.md` に設定を書く。FR-009a、`contracts/ui.md` の「表示の条件」、`quickstart.md` の手順 1 も、この条件に合わせて更新する

## Phase 7: レビュー・仕上げ

- [ ] T037 PR の前に `audit` で差分を点検する。指摘があれば直す（CLAUDE.md §0）
- [ ] T038 `spec-reviewer`（spec・docs・文言）と `tech-reviewer`（コード）にレビューを依頼する。両方の観点が関わるので、両方に依頼する

## 依存関係

- Phase 1 → Phase 2 → Phase 3（US1）→ Phase 4（US2）。Phase 5（US3）は Phase 2 の後ならいつでも（US1 と並行できる）
- T019（削除の前に数える）は T018 の後。T020（画面）は T016・T018 の後
- T034（有効にする前の確認）は、T035 と、欠航の観測（001 T042）の後

## 並列の例

- Phase 2 のテスト（T004〜T008）は、すべて別のファイルなので並行できる
- T022・T023・T025 は別のファイルで、並行できる

## 実装の進め方

1. **MVP**：PR 1〜3（数える・表示する・分離する）。ただし、欠航の定義が空のままなので、本番では何も数えず、画面も出ない（既定無効）
2. PR 4 で、止める・消す手段をそろえる。**有効にする前に、PR 4 まで済ませる**
3. PR 5 で、001 との矛盾を解消し、運用の文書をそろえる
4. 天気を使う第2段階（案D）は、このタスクに含めない。U-C・U-D が決まってから、plan を改める
