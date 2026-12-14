# Implementation Plan: 欠航のしやすさ（過去の集計にもとづく予報）

**Branch**: `002-cancellation-outlook` | **Date**: 2026-12-12 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `/specs/002-cancellation-outlook/spec.md`

## Summary

日付が変わった直後の削除の直前に、前日の運航情報（001 の保存先）から、方向ごとの予定便数と欠航便数だけを数え、年月 × 方向の集計として、本番のボリューム上の DB（時刻表と同じ DB）に足し込む。集計は、001 の削除（`app:operation:prune`）が当日を過ぎた運航情報を消す**直前**に行う。削除は集計の成否に依存しない（FR-014）。`/outlook`（仮）が、同じ暦の月を年をまたいで足した実数と 3 段階の目安を、予報として表示する。足すのは終わった月だけ（その月の最終日を数え終えてから。FR-006a）。毎日の差分から日ごとの値が分からないようにするため。機能の既定は無効で、集計の取得・保存・表示は 1 つの設定で止められ、保存した集計は専用のコマンドで消せる（FR-009）。

この計画の対象は**第1段階（案A）だけ**。天気を使う第2段階（案D）は、U-C・U-D が決まるまで設計しない。欠航の数え方は U-1（欠航の状態値が未観測）が決まるまで有効にしない（FR-004）。（→ 2026-12-13 に有効にし、同日の欠航で状態値を観測した。検証記録 §6、§11.9）

## Technical Context

**Language/Version**: PHP 8.4（本番イメージは 001 と同じ）

**Primary Dependencies**: Symfony 7.4（Console、Twig、Doctrine ORM + Migrations、Monolog）。依存の追加はしない

**Storage**: 時刻表と同じ SQLite（本番はボリューム）。集計は 2 テーブル（`outlook_monthly_count`、`outlook_state`）。運航情報の保存先（tmpfs の SQLite）には何も足さない

**Testing**: PHPUnit（Unit / Integration / Functional）、PHPStan、PHP-CS-Fixer。MockClock。外部へのアクセスなし（この機能は外部 API を呼ばない）

**Target Platform**: 共用 VPS の 1 コンテナ。定期実行は既存の `app:operation:prune` の cron（10 分ごと）をそのまま使い、cron の行は足さない

**Project Type**: Web アプリ（サーバー描画）

**Performance Goals**: 集計は日に 1 回（日付の切り替わり直後の削除の実行時）。表示は DB の数行の読み取りだけ

**Constraints**: 便名・便ごとの状態・日ごとの結果を保存しない（FR-001〜003）。001 の FR-020（運航情報は当日分だけ）を変えない。ログに便の中身を出さない。集計の失敗が運航情報・時刻表の表示を妨げない（FR-013）。許諾は未確認（spec 冒頭、検証記録 §11.6）

**Scale/Scope**: 年月 × 方向で 1 年に 24 行。画面は `/outlook` の 1 ページ

## Constitution Check

`.specify/memory/constitution.md` はひな形のままなので、`CLAUDE.md` を基準にする。

| 原則 | 判定 | 備考 |
| --- | --- | --- |
| 正確性と利用許諾の優先（§2） | **差異あり（運営者が受け入れた）** | 集計の保存は許諾が未確認（検証記録 §11.6）。下の Complexity Tracking。既定無効・停止・削除を備える |
| 古い情報を現在の状況として出さない（§2） | 適合 | 集計は現在の状況ではなく、予報・目安と明記。当日の運航状況と混ぜない（FR-008） |
| 鮮度の閾値を設定値にし、超えたら「最新」と見せない（§8） | **差異あり（U-I は未決。有効化の前に決めて実装する。T034・T039 の必須条件。FR-009b）** | 001 が止まる・欠航の定義が空・境目が不正のときは、表示しない（FR-009a）。数える処理だけが止まった場合の閾値は、U-I で決める |
| 推測で運航状況を作らない（§2） | 適合 | 実数 + 3 段階。％は出さない。下限未満は実数も段階も出さない（期間と日数だけ） |
| 依存の向き（§4） | 適合 | 集計の保存は Infrastructure、数え方・段階は Domain/Application |
| Controller から Doctrine を呼ばない（§4） | 適合 | UseCase 経由 |
| cron + Console（§3） | 適合 | 既存の prune の cron を使う |
| Doctrine ORM + Migrations（§3） | 適合 | 001 の運航情報は DBAL だったが、集計は永続するので ORM + Migrations を使う |
| 自動公開のゲート（§7） | **差異あり（運営者決定による例外。検証記録 §11.6）** | 既定無効。運営者が有効化を記録するまで有効にしない。下の Complexity Tracking の 1 行目と同じ |
| 不要な抽象化を避ける（§4・§11 の 8） | 適合 | 段階の求め方だけ差し替え可能にする（spec の Assumptions）。ほかは足さない |

設計（Phase 1）の後に見直した。判定は変わらない。

## Project Structure

### Documentation (this feature)

```text
specs/002-cancellation-outlook/
├── spec.md
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── tasks.md
├── checklists/
│   └── requirements.md
└── contracts/
    ├── ui.md
    └── commands.md
```

### Source Code (repository root)

```text
src/
  Domain/Outlook/
    CancellationDefinition.php       # どの状態を欠航と数えるか（U-1 まで空）
    OutlookStage.php                 # 少ない / ややある / 多い
    OutlookStageScale.php            # 実数から段階を決める（差し替え可能な部分）
    CalendarMonthSummary.php         # 同じ暦の月を年をまたいで足した結果
  Application/
    DTO/                             # DayOutcome, MonthlyCount, OutlookProgress, OutlookView
    Purge/OutlookSpaceNotReclaimed.php   # 行は消えたが、ファイルの書き直しに失敗した
    Outlook/
      OutlookSwitch.php              # 機能の有効・無効（OperationSwitch と同じ形）
      OutlookVisibility.php          # /outlook を出す条件（機能・欠航の定義・運航状況・境目。FR-009a）
      SkipReason.php                 # 数えなかった理由の種類（ログ用）
      CountClosedDays.php            # 削除の直前に、過ぎた日を数える
      DayOutcomeCounter.php          # スナップショット → 予定便数・欠航便数
    Port/
      OutlookRepositoryInterface.php
      OperationStoreInterface.php    # findClosedSnapshots() を足す
    UseCase/
      GetOutlook.php
      PurgeOutlook.php
      PruneFlightOperations.php      # 変更：削除の前に、同じロックの下で CountClosedDays を呼ぶ（prune と sync の両方が通る）
  Infrastructure/
    Persistence/Doctrine/
      Entity/OutlookMonthlyCount.php
      Entity/OutlookState.php
      DoctrineOutlookRepository.php
    Persistence/Operation/SqliteOperationStore.php   # findClosedSnapshots() を足す
  Presentation/Controller/OutlookController.php
  Command/
    PurgeOutlookCommand.php          # app:outlook:purge
    OutlookStatusCommand.php         # app:outlook:status
migrations/Version20261212090000.php
templates/outlook/index.html.twig
config/services.yaml                 # OutlookSwitch、段階の境目の設定
tests/{Unit,Integration,Functional}/...
```

**Structure Decision**: 既存の Clean/Hexagonal 構成（CLAUDE.md §4）に合わせる。集計の保存は時刻表と同じ DB（ORM + Migrations）。運航情報の保存先は読むだけで、書き込みを足さない。

## Complexity Tracking

| 差異 | 必要な理由 | 単純な代案を採らない理由 |
|------|------------|--------------------------|
| 許諾が未確認のまま集計を保存する（§2） | 運営者決定（2026-12-12、検証記録 §11.6）。履歴は日付で取れないため、ためなかった日は取り戻せない | 問い合わせを待つ案は、運営者が採らなかった。代わりに、既定無効・停止・全削除・便ごと／日ごとの記録の禁止で影響を小さくする |
| 001 の FR-020・021・022 を改訂する（spec の U-G） | 集計の保存は、001 の「履歴は保存しない」の例外になる | 改訂せずに進めると、2 つの仕様が矛盾する。実装のタスクに 001 の改訂を含める（research.md R-7） |
