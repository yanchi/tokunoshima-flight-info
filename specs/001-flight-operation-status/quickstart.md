# Quickstart: 動作の確認

## 準備
- `composer install`。テストは外部の API を呼ばない。
- 手元で実データを見る場合だけ、`.env.local` に `ODPT_CONSUMER_KEY` と `OPERATION_STATUS_ENABLED=1`。本番には設定しない。

## 自動テスト
```bash
vendor/bin/phpunit && vendor/bin/phpstan analyse && vendor/bin/php-cs-fixer fix --dry-run && composer lint
```
受け入れシナリオ（spec.md の User Story 1〜3）を、架空データの Functional テストで確かめる。特に：無効なら画面が変わらない、期限切れ、0時またぎ、空の応答、社名を含む自由記述、結び付けられない便。

## 手元で実データを確認（欠航日など）
```bash
php bin/console app:operation:sync && php -S 127.0.0.1:8000 -t public
```
- `/` を開き、提供元の内容と画面を突き合わせる（SC-005）。2分ごとに同期を実行する。
- 記録するのは、状態値、項目の有無、件数などの要点だけ。
- **翌日に `php bin/console app:operation:prune` を実行し、生データを保存していれば削除する。** 開発用のログと、端末のバックアップに残らないことは未確認（U-11）。

## 画面の期限切れ
スマートフォンで開いたまま期限を過ぎる、画面を消して戻る、「戻る」操作で、状況が隠れることを確かめる。
