# Quickstart: 検証の手順

## 前提
- PHP は php@8.4（8.4.28）を PATH に置く。`vendor/bin/phpunit` は `config/reference.php` を書き換えるので、後で戻す。PHPStan は `--memory-limit=1G`。
- 外部へアクセスしない。天気は MockHttpClient か既存の fake を使う。

## 1. 自動テスト
```bash
php bin/phpunit tests/Unit tests/Integration
vendor/bin/phpstan analyse --memory-limit=1G
vendor/bin/php-cs-fixer fix --dry-run --diff
composer lint
```
期待：すべて成功。確かめる場面（内容は、`/speckit-tasks` で作る `tasks.md`）：
- 段階が出る日は控えが残り、出ない日は残らない（FR-003）
- 同じ日・方向の控えは上書きされる（最後の値）
- 数えると、控えの段階の行に予定・欠航・1 日が足され、控えが消える
- 数えられなかった日の控えも消える
- 足す処理が失敗しても、月ごとの集計は確定する（FR-006）
- 境目の違う行は足し合わせない（FR-001）
- 無効のとき、何も控えず、何も足さない。ただし、過ぎた日の控えは消える。無効にした後に残った控えは、足されずに消える
- `/outlook` を出す条件（`OutlookVisibility`）を満たさないとき、控えない
- `OutlookSwitch` が off のときも、控えが増えない
- `count()` が例外を投げても、過ぎた日の控えは消える
- 片方の方向だけ数えられた日（`SkipReason`）は、もう一方の控えも消える
- JST の日付の境目（15:00 UTC の前後）で、「翌日」が正しい
- 控えの savepoint の失敗をトリガーで起こしても、月ごとの集計は確定する（既存の `DoctrineOutlookRepositoryTest` と同じ方法）
- 控えの書き込みが、数えと同時に動かない（ロック）
- `0.05` と `0.050` が同じ境目の指紋になる
- 月末の日（例：01-31）の控えは、対象日の月（2027-01）の行に足される。日付が変わった後に数えても、翌月にならない
- `/about`・`/sources` の文言が、有効・無効で切り替わる（Functional）
- `--weather-only`・全部・許諾終了時の削除で、2 テーブルが消える（FR-005）

## 2. 手元の確認（開発 DB）
```bash
php bin/console app:outlook:status          # 表が出る（空）
php bin/console app:outlook:purge --weather-only
```
期待：エラーなし。表に日ごとの値が出ない。

## 3. 本番（有効化の後。運営者の作業）
- 有効化の直後：`app:outlook:status` で `Accuracy record: yes`。
- 最初の日ごとの目安が出る前は、`Stage notes waiting` は 0 のまま（正常）。翌日の段階が `/outlook` に出ている日に限り、その後の最初の取得で 1 以上になる。
- 控えのあった日は、日付が変わった後の最初の数えで、数えた日の控えが消え（翌日分の控えは残る）、段階ごとの表に 1 日が増える。
- 欠航のあった日の翌朝に、出した段階の行の欠航便数が増える（便名・状態は出ない）。
