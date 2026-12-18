# 本番のデプロイ手順

構成は、運営者の別プロダクトの構成を参考にした（運営者指示、2026-11-19）。VPS 上のホスト nginx が 80/443 を受け、このサイトのコンテナ（`127.0.0.1` のポート）へプロキシする。VPS の IP・ユーザー名・認証情報・同居するサービスの情報は、この公開リポジトリに書かない（VPS 上のファイルだけに置く。自動デプロイを作らない間、GitHub の Secrets は使わない）。

```
インターネット
   ↓ 80/443
ホスト nginx（TLS は certbot）
   └─ DOMAIN → 127.0.0.1:<空いているポート>  tokunoshima-flight-info
                  └─ app  nginx + php-fpm（1コンテナ）。SQLite はボリューム
```

| ファイル | 役割 |
| --- | --- |
| `docker/production/Dockerfile` | 本番イメージ（PHP 8.4.27 に固定）。`docs/`・`.env.local` 系・`tests/` は入れない（`.dockerignore`） |
| `docker/production/entrypoint.sh` | 起動時に `bin/release` を www-data で実行し、失敗したら起動しない（Issue #6） |
| `compose.prod.yml` | 本番の起動定義。設定は実環境変数だけで渡す |
| `deploy/nginx/tokunoshima-flight-info.conf` | ホスト nginx の vhost の雛形 |
| `deploy/nginx/error-5xx.html` | ホスト nginx が 502・503・504 を返すときの静的な日本語の画面（下記「502・503・504 の画面」） |
| `deploy/.env.production.example` | VPS に置く `.env.production` の雛形 |
| `bin/release` | 設定の確認・migrate・キャッシュ。イメージの中で動く |
| `scripts/verify-prod.sh` | 本番等価のスモークテスト。CI の全 PR で実行する |

## 決まっていること・この手順の前提

- 設定は実環境変数だけで渡す（運営者決定、2026-11-19）。`.env.local`・`.env.prod.local`・`.env.local.php`（`composer dump-env`）はイメージに含めない。Git の `.env`（既定値だけ）は含まれる。
- 本番のコンテナは1台。cron の同期と、運営者が手で実行するコマンド（`app:timetable:gate`・`app:timetable:purge`）は、同じコンテナの中で `docker compose exec` で実行する（ロックが `LOCK_DSN=flock` のファイルで、コンテナの外とは共有できないため。`docs/data-source-verification.md` §7 手順 7）。コンテナの中で cron のデーモンは動かさず、VPS の cron から `exec` する。**「1台」「cron は `docker compose exec`」は、私が決めた前提で、運営者に未確認。**
- ほかのサービスと同じ VPS に同居する可能性があるので、ホスト nginx の 80/443 には手を付けず、このサイトは `127.0.0.1` の空きポートだけを使う。DOMAIN は `flight.isl-mentor.com`（運営者決定、2026-11-27。2026-11-30 に A レコードを設定し、HTTPS にした。AAAA は設定していない。同日に一般に公開した）。**VPS の構成とポートは運営者に未確認。**
- 今は本番のみで、ステージングは作らない（運営者決定、2026-11-19）。
- 自動デプロイ（GitHub Actions から SSH）は作らない。CI は、全 PR でスモークテスト、`main` で GHCR へのイメージの push（コミット SHA のタグ）までを行う。VPS への反映は手で行う（次の PR で自動化するかは未決定）。

## 環境変数

`compose.prod.yml` が、`.env.production`（VPS 上のファイル）から次を渡す。

| 環境変数 | 値 | 備考 |
| --- | --- | --- |
| `APP_IMAGE` | `ghcr.io/yanchi/tokunoshima-flight-info:<コミット SHA>` | `latest` は使わない（未設定だと compose が止まる） |
| `APP_PORT` | 既定 `8003`（例） | VPS で空いているポートにする。ホスト nginx の `proxy_pass` と揃える |
| `APP_SECRET` | 本番用の乱数（`openssl rand -hex 32`） | Git に置かない。空は不可 |
| `CONTACT_RECIPIENT` / `CONTACT_FROM` / `MAILER_DSN` | 問い合わせの3設定 | どの画面にも出さない。`MAILER_DSN` は `smtp://ユーザー名:パスワード@ホスト:587`（`@` は `%40`、記号は URL エンコード。compose が読むので `$` は `$$`）。`null://` `native://` は拒まれる。`CONTACT_FROM` は `MAILER_DSN` の認証と同じアドレスにする（さくらで必要かは未確認） |
| `ODPT_CONSUMER_KEY` | ODPT のアクセストークン（本番は 2026-11-30 に設定） | `docs/data-source-verification.md` §7 手順 6 の判定が Go になった後に設定する。許諾が終わったら消す（§2「許諾終了時の削除」。`.env.production` から消し、`dc up -d` でコンテナを作り直す。`restart` では変わらない） |
| `TIMETABLE_WARN_AFTER_SECONDS` / `TIMETABLE_SUSPEND_AFTER_SECONDS` | 既定（259200 / 604800） | `0 < 警告 < 停止 ≤ 604800` を満たすこと |
| `TIMETABLE_AUTO_PUBLISH` | 本番は `1` にする（運営者決定、2026-12-10。手順は下の「時刻表の自動公開を有効にする」） | `1` のとき、時刻表を公式時刻表と照合せずに公開する。空なら照合済みの期間だけ（`docs/data-source-verification.md` §7 手順 7「照合なしの自動公開」） |
| `GA_MEASUREMENT_ID` | Google アナリティクス 4 の測定 ID（`G-XXXXXXXXXX`） | 空なら、タグも `/about` の「アクセス解析」の説明も出ない。手順は下の「アクセス解析と Search Console を有効にする」 |
| `OPERATION_STATUS_ENABLED` | 空（無効） | `1` のときだけ、運航情報（当日の遅れ・欠航など）を取得して表示する。**Go 判定（`docs/data-source-verification.md` §10）の前は設定しない。** 有効にするには `ODPT_CONSUMER_KEY` も要る |
| `OPERATION_MAX_AGE_SECONDS` / `OPERATION_FUTURE_TOLERANCE_SECONDS` | 既定（420 / 60） | データ生成時刻からの表示の上限と、未来の時刻の許容（秒） |

`compose.prod.yml` が固定する値（`.env.production` では変えない）：`APP_ENV=prod`、`APP_DEBUG=0`、`DATABASE_URL`（ボリューム `/var/www/html/var/data/tkn.db`）、`OPERATION_DATABASE_URL`（tmpfs の `/var/www/html/var/operation/operation.db`。当日分だけで、ボリュームにもバックアップにも入れない。コンテナを作り直すと消え、次の同期で取り直す）、`SYMFONY_TRUSTED_PROXIES=REMOTE_ADDR`、`LOCK_DSN`（イメージの既定 `flock`）。`DEFAULT_URI` と `APP_SHARE_DIR` は `.env` の既定のまま（本番で変える必要があるかは未確認）。

`SYMFONY_TRUSTED_PROXIES=REMOTE_ADDR` は、コンテナに届くのがホスト nginx だけ（`127.0.0.1` にだけ公開）という前提で、直前の接続元を信頼する。設定しないと、全員が1つの接続元として数えられ、`/contact` の送信回数の枠（接続元ごとに 1 時間 5 回）を全員で共有して止まる（`docs/data-source-verification.md` §8「問い合わせフォーム」）。本番で、2つの接続元の送信回数の枠が分かれることを確認した（2026-11-30）。

## 初回の準備（VPS で1回だけ）

1. 空きポートの確認：`sudo ss -ltnp | grep ':8003 ' || echo 空いている`（8003 は例）。使われていれば、`APP_PORT` と vhost の `proxy_pass` を同じ別のポートにする。
2. ディレクトリと設定：

   ```bash
   sudo mkdir -p /opt/tokunoshima-flight-info
   sudo chown "$USER":"$USER" /opt/tokunoshima-flight-info
   cd /opt/tokunoshima-flight-info
   # デプロイするコミットの compose.prod.yml、deploy/.env.production.example、
   # deploy/nginx/tokunoshima-flight-info.conf、deploy/nginx/error-5xx.html を置く（手で転送する。GitHub のそのコミットのファイルから）
   cp .env.production.example .env.production
   chmod 600 .env.production        # 値を入れる。コミットしない
   # 静的な画面は、秘密のファイル（.env.production、backups/）と別のディレクトリ static/ に置く
   chmod 755 /opt/tokunoshima-flight-info
   install -D -m 644 error-5xx.html static/error-5xx.html
   ```

3. イメージの取得：`main` の CI が GHCR に push したイメージを pull する。パッケージは public で、VPS に認証情報を置かずに pull できる（2026-11-27 の初回デプロイで確認。2026-11-30 にも匿名で取得できることを確認）。イメージには公開リポジトリのコードだけが入り、秘密も ODPT のデータも入らない（`.dockerignore`）。
4. 起動：`docker compose -f compose.prod.yml --env-file .env.production up -d --wait`。entrypoint が `bin/release` を実行し、失敗するとコンテナは止まる（`restart: unless-stopped` なので再起動を繰り返す。`docker compose logs app` で原因を見る）。この時点では、VPS 自身から `curl http://127.0.0.1:<APP_PORT>/about` で見られるだけで、外からは見えない。
5. 「Phase 1 MVP の公開の確認」（下記）のうち、127.0.0.1 で確かめられるものを済ませる。
6. **公開する手順（確認が済んだ後に行う）**：DNS の A レコードを VPS に向け、ホスト nginx の vhost を入れて certbot を実行する。この時点で、サイトはインターネットから見える。HTTPS 経由でしか確かめられない項目（下記）は、この後でないと確かめられない。その間は、vhost で運営者の接続元だけを許可し、確認が済んでから制限を外すと決めた（運営者決定、2026-11-30）。ホスト上の確認のために `127.0.0.1` も許可する。接続元の IP は、このリポジトリに書かない。`allow`・`deny` は `server` に書き、`/.well-known/acme-challenge/` の `location` には `allow all;` を足す。この形で、certbot の取得と、更新の `--dry-run` が通った（2026-11-30）。ただし、モバイル回線の IP が変わって運営者が開けなかったため、運営者の判断で、同日に制限を外して公開した。

   ```bash
   # DNS の反映後
   sudo cp deploy/nginx/tokunoshima-flight-info.conf /etc/nginx/sites-enabled/
   sudo sed -i 's/DOMAIN/<実ドメイン>/' /etc/nginx/sites-enabled/tokunoshima-flight-info.conf
   sudo nginx -t && sudo systemctl reload nginx
   sudo certbot --nginx -d <実ドメイン>
   ```

## リリース（デプロイ）の手順

`main` の CI（スモークテストを含む）が通り、GHCR にコミット SHA のイメージができてから行う。

1. バックアップ。マイグレーションは1件ずつコミットされ（`all_or_nothing` は未設定）、途中で止まると DB が途中の版のまま残る。書き込み中のファイルの単純なコピーは不整合になるので、`sqlite3 .backup` を使う：

   ```bash
   cd /opt/tokunoshima-flight-info
   dc() { docker compose -f compose.prod.yml --env-file .env.production "$@"; }
   dc exec -T app sqlite3 /var/www/html/var/data/tkn.db ".backup /tmp/tkn-backup.db"
   mkdir -p backups && chmod 700 backups && dc cp app:/tmp/tkn-backup.db "backups/tkn-$(date +%Y%m%d-%H%M%S).db"
   dc exec -T app rm /tmp/tkn-backup.db
   ```

   バックアップには ODPT 由来の時刻表が入る。ODPT が許諾した DB の保存は「時刻表は次の取得まで」（`docs/data-source-verification.md` §9 M1）なので、**バックアップを残す期間は未決定**（事務局には確認していない）。決めるまでは、リリースが成功して手順 4 の確認が済んだら、そのバックアップを消す。許諾が終わったときは、`backups/` も削除の対象（同文書 §2「許諾終了時の削除」手順 7）。

2. cron の同期を止める（crontab の行をコメントアウト。運航情報の2行を登録した後は、それも）。そのあと、動いている同期が終わるのを待つ（`flock /tmp/tkn-sync.lock true`。cron と同じロックのファイルで、同期1回は最悪で約 240 秒。運航情報は `flock /tmp/tkn-operation-sync.lock true`）。待たずに切り替えると、同期はコンテナの停止（30 秒後に強制終了）で途中で切れる。**許諾が終わった後のデプロイ（`docs/data-source-verification.md` §2「許諾終了時の削除」手順 8）では、手順 5 で同期の cron を戻さない。**
3. `compose.prod.yml` が変わったコミットのときは、VPS のファイルを置き直す（運航情報の tmpfs と環境変数を加えたコミットは、これに当たる。古いファイルのままだと、`.env.production` に運航情報の設定を書いてもコンテナに渡らない）。`.env.production` の `APP_IMAGE` を新しい SHA に書き換え、`dc pull && dc up -d --wait`（healthy にならなければ 0 以外で返る）。コンテナが作り直され、entrypoint が `bin/release`（設定の確認 → migrate → キャッシュ）を実行する。公開中のコンテナで `bin/release` を手で実行しない（`var/cache/prod` を消すため）。
4. `dc ps` で healthy を確認し、`dc logs --tail=50 app` にエラーがないことを見る。`deploy/nginx/error-5xx.html` が変わったコミットのときは、`install -m 644` で `static/` に置き直す（静的なファイルなので nginx の reload は要らない）。vhost が変わったときは、`sudo nginx -t && sudo systemctl reload nginx`。
5. cron を戻す（許諾が終わった後は戻さない。`docs/data-source-verification.md` §2 手順 8 のとおり、cron に `app:timetable:sync` がないこと、キーがないことを確かめる）。

失敗したとき（`bin/release` が止まる、起動しない。nginx や php-fpm が起動に失敗し続けた場合も、コンテナが終了して再起動される）：旧コンテナは、すでに置き換わっている。利用者には、ホスト nginx の静的な日本語の画面（502・503・504。下記「502・503・504 の画面」）が見える。このサイトは止まっていて、「更新停止／要公式確認」の画面ではない（非公式の旨、公式運航情報の案内、ODPT のクレジットは出る）。

直すか、`APP_IMAGE` を前の SHA に戻して `dc up -d --wait` する。**migrate が途中で止まっていたら**、旧イメージで起動する前に、下の手順で手順 1 のバックアップを戻す。cron は、この手順が終わるまで止めたままにする。

### バックアップから DB を戻す

`/opt/tokunoshima-flight-info` で行う（`dc` は手順 1 で定義した関数）。

1. コンテナを止める：`dc down`（`-v` は付けない）。
2. ボリューム名を確かめる：`docker volume ls`（通常は `tokunoshima-flight-info_tkn-data`）。
3. バックアップをボリュームに書き戻す（`<ファイル名>` は `backups/` の中の、戻したいもの）：

   ```bash
   docker run --rm -v tokunoshima-flight-info_tkn-data:/data -v "$PWD/backups:/b:ro" alpine sh -c 'cp /b/<ファイル名> /data/tkn.db && chown 82:82 /data/tkn.db && rm -f /data/tkn.db-wal /data/tkn.db-shm /data/tkn.db-journal'
   ```

   `82:82` は Alpine の www-data の uid/gid。
4. 旧イメージに戻すときは、`.env.production` の `APP_IMAGE` を前の SHA に書き換える。
5. 起動して確かめる：`dc up -d --wait`、`dc ps` で healthy、`dc logs --tail=50 app` にエラーがないこと。
6. cron を戻す（上の手順 5 と同じ条件）。

注意：

- purge より前のバックアップを戻すと、ODPT のデータが DB に戻る（許諾が終わった後は戻さない）。
- 旧イメージに戻したとき、DB に新しいコードにないマイグレーションが残っていても、`migrate` は警告を出すだけで 0 で終わり、コンテナは healthy になる。戻すときは、DB も同じ時点に戻す。
- 確認の範囲（2026-12-10）：手元の Docker（arm64 の Mac、本番用の Dockerfile と `compose.prod.yml`）で、手順 1 のバックアップと上の 1〜3、5 の起動と healthy の確認を試し、DB の dump がバックアップ前と一致した（5 のログの確認は試していない）。migrate の途中停止は、手でデータとマイグレーションの記録を変えて再現した（失敗するマイグレーションは流していない）。入れたのは架空の目印データ。**VPS では試していない。** 4（前の SHA のイメージへの差し替え）と 6 も試していない。

**`docker compose down -v` は実行しない。** ボリューム（DB）が消える。

古いイメージの掃除は、このリポジトリのイメージだけを対象にする。`docker image prune` は使わない（同居する別サービスのロールバック用イメージまで消える）。

## 502・503・504 の画面

アプリに届かない間（デプロイでコンテナを作り直す間、起動に失敗し続けているとき、アプリが応答せず `proxy_read_timeout` を超えたとき）は、アプリではなくホスト nginx が 502・503・504 を返す。既定の英語の画面では、非公式の旨・公式運航情報の案内（CLAUDE.md §6）が出ないため、`deploy/nginx/error-5xx.html` を返す。「静的な日本語の画面を返すこと」は、運営者の決定（2026-11-27）。

- 内容：ページを表示できない旨、公式運航情報の案内文（社名・リンク・URL なし）、航空会社への問い合わせをご遠慮いただく旨、ODPT のクレジット、非公式サイトである旨。運航のデータは表示しない。
- ODPT のクレジットは入れる（運営者決定、2026-11-27。`docs/data-source-verification.md` §2「クレジットを出す条件」のとおり、エラーの画面も含め、常に出す）。ただし、ガイドライン 3.1 の文のうち「以下のお問い合わせフォームにお願いします」の一文は、アプリが止まっている間はフォームに届かないので入れない。代わりに、案内文の中で「お問い合わせは、時間をおいて、お問い合わせフォームをご利用ください。」とする（リンクなし。CLAUDE.md §6 の指定文言「お問い合わせは〇〇まで。」からの例外で、運営者決定、2026-11-27）。この画面にあるクレジットも、許諾終了後は外す（`docs/data-source-verification.md` §2「許諾終了時の削除」手順 8）。
- **文言は運営者が確認した（2026-11-27、会話）。** 実際の表示（スマートフォンの幅、ダークモード）は未確認。本文は、アプリの 5xx の画面（「サーバーで問題が起きたため…」）と違い、原因を言わない（デプロイ中にも出るため）。「エラーコード」と、フェリーの運航情報へのリンクは入れていない（静的なファイルでは、ステータスごとの出し分けや設定値 `sibling_ferry_site_url` との二重管理になるため）。
- `proxy_intercept_errors` は付けない。アプリが返す 500 の画面（例外の内容を出さない画面）は、そのまま返る。
- **範囲外：** コンテナの中の nginx（`docker/production/nginx.conf`）が返す 502・504（php-fpm が落ちてからコンテナが終了するまでの間、PHP の処理が `fastcgi_read_timeout` を超えたとき）は、ホスト nginx を素通りして、英語の画面のまま届く。これを範囲外として受け入れるかは、運営者に未確認。
- 置き場所：VPS の `/opt/tokunoshima-flight-info/static/error-5xx.html`。`.env.production` や `backups/` と同じディレクトリには置かず、`static/` を `root` にする。`location = /error-5xx.html` は完全一致で `internal` なので、直接アクセスは 404 になる。ファイルがないとき、`try_files` により状態コードは 502 のまま残る（ローカルの nginx で確認した。付けないと、障害中は全ページが 404 になる）。
- 権限：`/opt/tokunoshima-flight-info` は 755、ファイルは 644（初回の準備のコマンド）。nginx の実行ユーザーが読めるかは、`ps -o user= -C nginx | sort -u` で調べたユーザーで `sudo -u <ユーザー> test -r /opt/tokunoshima-flight-info/static/error-5xx.html && echo ok` と確かめる。この VPS は SELinux が無効（確認済み）。
- 確かめ方（**公開前、vhost を置いて reload した後、certbot の前に**）：`dc stop` で止め、`curl -i -H 'Host: <実ドメイン>' http://127.0.0.1/` が 502 で日本語の画面を返すことを見て、`dc start` で戻す（`dc` は「リリース（デプロイ）の手順」の 1 で定義する関数）。certbot の後は、80 番が 301 を返すだけになるので、`curl -i --resolve <実ドメイン>:443:127.0.0.1 https://<実ドメイン>/` を使う。公開中のサイトで `dc stop` すると、サイトが止まるので、公開後は行わない。**本番では、certbot の前に HTTP で確認した（2026-11-30。502 と日本語の画面、直接アクセスは 404）。HTTPS の下と、スマートフォンの幅・ダークモードの表示は未確認。**

## 同期（cron）と手動コマンド

VPS の cron から、起動中のコンテナの中で実行する：

```cron
# 1日1回（運営者決定、2026-11-30）。時刻表の公開の中で、この行を登録した（2026-11-30）
30 5 * * * cd /opt/tokunoshima-flight-info && flock -n /tmp/tkn-sync.lock docker compose -f compose.prod.yml --env-file .env.production exec -T -u www-data app php bin/console app:timetable:sync 2>&1 | logger -t tkn-timetable-sync
```

- 同期のログ（JSON）は、コマンドの標準エラーに出る。上の例は VPS の syslog に流す。保存先は VPS の syslog、確認は週1回と画面の警告に気づいたとき（運営者決定、2026-11-30）。**保存期間は未決定**で、公開の条件にしない（運営者決定、2026-11-30。`docs/data-source-verification.md` §2 手順 9）。VPS の今の設定では、syslog（`/var/log/messages`）は週ごとに切り替えて4世代を残す（2026-11-30 確認）。
- 間隔は1日1回で、警告の閾値（既定 3 日）の半分以下にする条件を満たす（`docs/data-source-verification.md` §7 手順 7）。同期1回は最悪で約 240 秒かかる（`flock -n` で重なりを避ける）。1日1回の呼び出しは、確認した呼び出し回数の上限（`docs/data-source-verification.md` §1）とガイドライン 2.2.2（更新の通知から1週間以内の反映）に収まる。
- パイプで `logger` に渡すと、同期の終了コード（取得失敗などで 1）は cron に届かない。終了コードは監視せず、下記「監視」の `/health` で気づく。ただし、同期が失敗し始めてから `/health` が `stale` になるまで、警告の閾値（既定 3 日）かかる。
- 手動コマンドも同じコンテナで：`dc exec -u www-data app php bin/console app:timetable:gate set ...`（`www-data` で実行する。root だと、ログやキャッシュが root 所有になる）。

### 運航情報の同期と削除（Go 判定の後に登録する）

**Go 判定（`docs/data-source-verification.md` §10）の前は、次の2行を登録しない。** 判定の後に、`.env.production` に `OPERATION_STATUS_ENABLED=1` を入れて `dc up -d` でコンテナを作り直し、登録する。

```cron
*/2 * * * * cd /opt/tokunoshima-flight-info && flock -n /tmp/tkn-operation-sync.lock docker compose -f compose.prod.yml --env-file .env.production exec -T -u www-data app php bin/console app:operation:sync 2>&1 | logger -t tkn-operation-sync
*/10 * * * * cd /opt/tokunoshima-flight-info && flock -n /tmp/tkn-operation-prune.lock docker compose -f compose.prod.yml --env-file .env.production exec -T -u www-data app php bin/console app:operation:prune 2>&1 | logger -t tkn-operation-prune
```

- `-u www-data` で実行する（root で作った DB ファイルは、画面を作る www-data が書けない）。
- `flock` のファイルは、時刻表の同期とも、互いにも別にする（同じにすると、同じ分に始まる削除が飛ばされる）。
- `app:operation:prune` は、今日（日本時間）でない分を消す。取得が止まっていても、日付の切り替わりから1時間以内に消す（仕様 SC-006）。
- ログには、方向・結果・件数・失敗の理由・呼び出しの残り回数だけが出る（便名・状態・時刻・自由記述は出さない）。syslog の保存期間は未決定。
- 同期は1日 720 回で、呼び出しは2方向で1日 1440 回（再試行を最大まで行って 4320 回）。

### 運航情報の表示をすぐに止める

1. `.env.production` の `OPERATION_STATUS_ENABLED` を空にして、`dc up -d` でコンテナを作り直す（`restart` では変わらない）。作り直すと、tmpfs の運航情報も消える。
2. cron の `app:operation:sync` を外す（無効の間は何も取得しない）。**`app:operation:prune` は残す。**
3. `/` に運航状況が出ないことと、`/health/operation` が `disabled` であることを確かめる。

止める前に開かれた画面には、その有効期限まで（長くて約7分）、状況が残る（画面の処理が動かない端末では、再読み込みまで残る）。

### 欠航のしやすさ（過去の集計）の有効化と停止（`specs/002-cancellation-outlook/`）

既定は無効。**検証記録 §11.6 のとおり、ODPT の許諾は未確認のまま運営者が進めると決めた機能**で、有効にする前に `specs/002-cancellation-outlook/tasks.md` T034 の確認を済ませ、検証記録 §10 に有効化を記録する。

設定（`.env.production`。どれも未設定なら無効）：

| 名前 | 内容 |
| --- | --- |
| `OUTLOOK_ENABLED` | ちょうど `1` のときだけ、数えて `/outlook` を表示する |
| `OUTLOOK_CANCELLED_STATUSES` | 欠航と数える状態の値（`OperationStatus` の値、カンマ区切り）。空のときは何も数えない。本番は `cancelled`（2026-12-13 に観測した。検証記録 §6、§11.9）。変えるときは、先に `app:outlook:purge` |
| `OUTLOOK_MIN_FLIGHTS` | 表示する最小の予定便数（既定 200） |
| `OUTLOOK_STAGE_LOW_RATE` / `OUTLOOK_STAGE_HIGH_RATE` | 3 段階の境目（0.02 / 0.05。2026-12-13 に運営者が承認。実測の根拠はない） |
| `OUTLOOK_STALE_AFTER_DAYS` | 「最後に数えた日」がこの日数を超えて古いときは、`/outlook` に「集計の更新が止まっています」と注記する（既定 7、指定は 2〜31。空・不正なら `/outlook` は 404）。運営者への通知はないので、注記や `app:outlook:status` で気づいたら、cron とログを確かめる |

- cron の行は足さない。既存の `app:operation:prune`（10 分ごと）が、当日を過ぎた運航情報を消す直前に、過ぎた日を数える。数える処理が失敗しても削除は実行される。
- 数える処理は、削除（`PruneFlightOperations`）の中にある。`app:operation:prune` と `app:operation:sync` のどちらが先に日付の切り替わりの削除を行っても、消す前に数える。
- **日付が変わった直後に、sync も prune も実行されない（`flock -n` で飛ぶ、コンテナの停止など）と、前日分は数えられない可能性がある**（`research.md` R-1）。次に動いた sync が新しい日のスナップショットを保存すると、前日分は残らない。飛んだ日は数えない（取り戻せない）。コンテナを作り直して tmpfs が消えた日も同じ。
- 画面には終わった月だけが出る（FR-006a）。月の最終日を数え終えてから、その月が足される。有効にした最初の月は、その月が終わるまで、画面に集計が出ない。
- 同じ sync の実行が日付をまたぐ（23:58 に始まって、再試行で 00:00 を過ぎる）と、取得の開始時刻から運航日が翌日になり、前日の行が置き換わって、前日分は数えられない（00:00 の prune が先にロックを取った場合だけ救われる）。001 を変えない方針（`research.md` R-1）なので受け入れている。
- デプロイ前の `app:check-deploy-config` は、`OUTLOOK_ENABLED=1` で、欠航の定義が空、または境目と下限（`OUTLOOK_MIN_FLIGHTS`）が不正のとき失敗する。`OPERATION_STATUS_ENABLED` が有効でないときは、警告を出すだけで失敗にしない（起動時にも実行され、失敗するとコンテナが終了して時刻表まで止まる。上の「運航情報の表示をすぐに止める」は `OPERATION_STATUS_ENABLED` だけを空にするので、その手順では、運航状況の表示が止まり、`/outlook` も 404 になる。時刻表は表示され続ける）。
- `/outlook` と `/` のリンクは、`OUTLOOK_ENABLED=1` で、かつ欠航の定義（`OUTLOOK_CANCELLED_STATUSES`）が空でなく、かつ運航状況（`OPERATION_STATUS_ENABLED=1`）が有効で、かつ境目と下限（`OUTLOOK_MIN_FLIGHTS`）が正しいときだけ出る。運航状況を止める（「運航情報の表示をすぐに止める」）と、`/outlook` も 404 になる。数える処理は `OUTLOOK_ENABLED` と欠航の定義だけで動く。
- 状態の確認：`dc exec -u www-data app php bin/console app:outlook:status`（有効・無効、最後に数えた日、月ごとの数えた日数・予定便数・欠航便数。便名・状態・日ごとの結果は出ない）。数えられたかは、この「最後に数えた日」が日付の切り替わりの後に進んだことと、ログ（`operation_sync` チャンネル）の `Finished days counted` で確かめる（数えなかった理由の種類も出る：`no_flights`、`fetch_stopped_early` など）。失敗は `Finished days could not be counted`（例外のクラスとコードだけ）。
- 止める：`.env.production` の `OUTLOOK_ENABLED` を空にして `dc up -d`（`restart` では変わらない）。`/outlook` が 404 になり、`/` のリンクが消え、数えなくなる。
- 保存した集計を消す：`dc exec -u www-data app php bin/console app:outlook:purge`（停止中でも実行できる。何度実行してもよい。失敗したら再実行する（行は消えていて、ファイルの書き直しだけが失敗したときも失敗で終わる。ほかの接続が DB を読んでいる間は、書き直しが待たされて失敗することがある）。SQLite のファイルは `VACUUM` で書き直すので、消した行のバイトは残らない）。
- **`backups/` の集計は消えない。** 集計は時刻表と同じ DB（`tkn.db`）にあるので、リリース手順で取るバックアップ（`backups/`、コンテナ内の `/tmp/tkn-backup.db`）に入る。ODPT から指摘を受けて消すときは、`app:outlook:purge` の後に、集計を含む古いバックアップも消す（バックアップに含めてよいかは U-B。有効にする前に運営者が決める。`tasks.md` T034）。許諾が終わるときの一括削除（`app:timetable:purge --confirm`）も、この集計を消す。

#### 日ごとの欠航便数の記録（`specs/005-daily-cancellation-record/`）

既定は無効。ODPT の許諾は未確認（検証記録 §11.11）。欠航のしやすさ（`OUTLOOK_ENABLED=1`）が有効なときだけ書く。

1. 有効にする前に、`/about`・`/sources` の文言を確認する。
2. 通常のリリース手順でデプロイする（マイグレーションで `outlook_daily_count` が増える）。
3. `.env.production` に `OUTLOOK_DAILY_RECORD_ENABLED=1` を書き、`dc up -d` する。
4. 2026-12-13 の分を 1 回入れる：`dc exec -u www-data app php bin/console app:outlook:daily-add 2026-12-13 --departure=7:1 --arrival=7:0`
5. 確認：`app:outlook:status` の `Daily record` が `yes`、`Days recorded` が増える。

- 取り出す：`dc exec -T -u www-data app php bin/console app:outlook:daily-export > outlook-daily.csv`（日ごとの値が出るので、cron やログには流さない。リポジトリに入れない）。
- 止める：`OUTLOOK_DAILY_RECORD_ENABLED` を空にして `dc up -d`。行は残るので、残っている間は `/about`・`/sources` の説明も出る。
- 手で入れるのは、数えたと確かめた日だけ。間違えた値を 1 日だけ直すコマンドはない（`app:outlook:purge` は集計全体を消す）。入れる前に値を見直す。
- 消す：`app:outlook:purge`（`--weather-only` では消えない。集計全体も消える）。`backups/` に残った分は手で消す。

#### 天気を使った、今日から 7 日先の目安（`specs/003-weather-outlook/`）

既定は無効。**欠航のしやすさ（上）が有効なときだけ**使える。気象業務法 第17条は未確認のまま、運営者が受け入れた（検証記録 §11.7）。

| 名前 | 内容 |
| --- | --- |
| `OUTLOOK_WEATHER_ENABLED` | ちょうど `1` のときだけ、天気を集計し、`/outlook` に日ごとの目安を出す |
| `OUTLOOK_WEATHER_GUST_WINDY_KMH` / `OUTLOOK_WEATHER_GUST_STRONG_KMH` | 最大瞬間風速（km/h）の `windy`・`strong` の境目（既定 45 / 65。2026-12-13 承認、検証記録 §11.10） |
| `OUTLOOK_WEATHER_VISIBILITY_POOR_M` | 最小視程（m）の `poor` の境目（既定 3000。2026-12-13 承認、検証記録 §11.10） |
| `OUTLOOK_WEATHER_MAX_AGE_SECONDS` | 取得した区分を画面に出してよい時間（秒。既定 43200、上限 86400）。cron の間隔より長くする |

- **境目は、運営者が承認してから `OUTLOOK_WEATHER_ENABLED=1` にする。** 集め始めた後に境目を変えると、区分の集計は 0 から数え直しになる（古い境目の行は残るが使わない。削除は不要。元に戻すとまた使う）。
- 天気は Open-Meteo.com（CC BY 4.0）から取る。呼び出しは、cron の予報の取得が 3 時間ごとに 1 回（1 日 8 回）、過去の天気が日付の切り替わりの直後に 1 回。無料枠（1 日 10,000 件）には十分収まる。広告や課金を足すと、無料では使えない。
- **cron を足す**（`OUTLOOK_WEATHER_ENABLED=1` にした後）：予報を取って、区分にして保持する（`OUTLOOK_WEATHER_MAX_AGE_SECONDS`）。画面は保持した区分を読むだけで、表示のときに取得元へ要求しない。

  ```cron
  10 */3 * * * cd /opt/tokunoshima-flight-info && flock -n /tmp/tkn-weather.lock docker compose -f compose.prod.yml --env-file .env.production exec -T -u www-data app php bin/console app:outlook:weather-refresh 2>&1 | logger -t tkn-weather-refresh
  ```

  コンテナを作り直すと、保持した区分は消える。次の cron まで（最長 3 時間）、`/outlook` の日ごとの欄は「今は天気の情報がないため、日ごとの目安を表示できません。」になる。デプロイの直後に、同じコマンドを手で 1 回実行すると、すぐ戻る。失敗しても、前に保持した分は、保持時間が過ぎるまで残る。
- 取得に失敗しても、ほかの表示と削除は止まらない。ログ（`operation_sync`）には、例外のクラスと固定の理由だけが出る（応答の中身は出ない）。保持した区分がなくなると、`/outlook` には「今は天気の情報がないため、日ごとの目安を表示できません。」と出る。過ぎた日の天気が取れなかった日は、取り直さず、区分なしで数える。
- 有効にした日から数え始めるので、目安が出るまで（区分の予定便数が `OUTLOOK_MIN_FLIGHTS` に届くまで）は、「集計がまだ足りません」と出る。
- 止める：`OUTLOOK_WEATHER_ENABLED` を空にして `dc up -d`、cron の `app:outlook:weather-refresh` を外す。ためた区分の集計だけを消すときは `app:outlook:purge --weather-only`（月ごとの集計は残る。天気を使った目安の当たり外れの集計と、前日に出した段階の控え（specs/004）も一緒に消える。天気の区分そのものではないが、このオプションで消す。名前と中身がずれるが、既存のオプションなので名前は変えない）。すべて消すときは `app:outlook:purge`。`backups/` に残った集計は、手で消す。
- 区分の集計は月ごとに持ち、表示には終わった月の分だけを使う（毎日の差分から、その日の欠航が分からないようにするため。002 FR-006a）。このため、有効にしてから最初の月が終わるまで、日ごとの欄は「集計がまだ足りません」のままになる。

#### 天気を使った目安の当たり外れの記録（`specs/004-outlook-accuracy/`）

既定は無効。ODPT の許諾は未確認（検証記録 §11.12）。結果は画面に出さない。運営者が `app:outlook:status` で見て、判断する。

| 名前 | 内容 |
| --- | --- |
| `OUTLOOK_ACCURACY_ENABLED` | ちょうど `1` のとき、かつ `/outlook` を出す条件を満たし、天気の機能（`OUTLOOK_WEATHER_ENABLED=1`）が有効なときだけ、翌日の目安の段階を控え、数え終えた日を集計に足す。どれかを満たさないと、`1` でも何もしない（`app:check-deploy-config` は警告を出すだけで、起動は止めない） |

- **有効にする手順**
  1. 運営者の確認は済んでいる（`research.md` の Open 1〜5、2026-12-18。バックアップと期限は 005 と同じ、`/about`・`/sources` の文案は承認済み、1 行が 1〜2 日分になる性質は受け入れ済み）。
  2. 通常のリリース手順でデプロイする（`outlook_stage_note`・`outlook_accuracy_count` を作るマイグレーションは PR 1 の deploy で入る。まだ入っていなければ、このデプロイで入る）。
  3. 有効にする日時を、検証記録 §10 に記録する（最初の日ごとの目安が出る前まで）。
  4. `.env.production` に `OUTLOOK_ACCURACY_ENABLED=1` を書き、`dc up -d` する。
  5. 確認：`app:outlook:status` の `Accuracy record` が `yes`。**最初の日ごとの目安が出る前は、`Stage notes waiting` は 0 のまま（正常。段階が出ない日は控えない。FR-003）。** 翌日の段階が `/outlook` に出ている日に限り、次の天気の取得（3 時間ごと）の後に 1 以上になり、日付が変わった後の最初の数えで、その日の控えが消え、表に 1 日が増える。
- **設定の境目を変えると**：`OUTLOOK_STAGE_LOW_RATE`・`OUTLOOK_STAGE_HIGH_RATE`（と天気の境目）を変えると、当たり外れの集計は別の行に分かれる（足し合わせない。FR-001）。`app:outlook:status` では、設定の欄が別の行として並ぶ。`OUTLOOK_MIN_FLIGHTS` を変えても、行は分かれない。
- **`app:outlook:status` の見方**：段階ごとの表（月・方向・段階・数えた日数・予定便数・欠航便数・欠航の割合）と、全期間の合計。**1 行が 1〜2 日分になりうる**ので、日ごとの結果を復元できる。端末の外に出さない（cron やログに流さない、リポジトリに入れない）。`Stage notes waiting` は行数だけで、控えの中身は出ない。
- **判断のしかた**：spec の「判断のしかた」に従い、運営者が見直しを決める（割合は表示するだけ）。
- **止める**：`OUTLOOK_ACCURACY_ENABLED` を空にして `dc up -d` → 実行中の weather-refresh が終わるのを待つ（`flock /tmp/tkn-weather.lock true`。実行中に消すと、直後に控えが書き戻される）→ `app:outlook:purge --weather-only`（天気の区分の集計と、段階の当たり外れの集計・控えを消す。月ごとの集計は残る）→ **`backups/` に残った分を手で消す**。無効にしても、過ぎた日の控えの消去は動く。すでにある集計は、`purge` で消すまで残り、残っている間は `/about`・`/sources` の説明も出る。
- **weather-refresh は、控えを書くときに、運航情報のロック（sync・prune と同じ）を待つ。** 待つロックでタイムアウトはないので、ロックを持つプロセスが止まったままになると、weather-refresh も終わらない（cron の `flock -n` で後の更新が飛ばされ、予報が保持時間を過ぎて消える）。天気の取得そのものは、ロックの外で行う。
- 控えの出発・到着は 1 つのトランザクションにまとまっていない。片方だけ書けたときは、もう片方は前回の控えのまま残る（次の更新、3 時間後に直る）。
- 控えの書き込みに失敗しても、天気の取得も、月ごとの集計も、数えも止まらない。ログ（`operation_sync`）には、例外のクラスとコードだけが出る（`The stage of tomorrow could not be noted`、`Old stage notes could not be deleted`）。

### 運航状況の通知メール（仕様 FR-028）

運航状況に、欠航・翌日に運航・時刻未定・到着地変更・画面に出せない値が出たとき、運営者にメールで通知する（2026-12-09 運営者決定）。

- **既定は無効。** `.env.production` の `OPERATION_ALERT_ENABLED` が、ちょうど `1` のときだけ有効（`OPERATION_STATUS_ENABLED=1` が前提。無効なら取得がないので通知もない）。
- 宛先・送信元・送信設定は、問い合わせ（`/contact`）と同じ `CONTACT_RECIPIENT`・`CONTACT_FROM`・`MAILER_DSN`。新しい秘密情報は増えない。本番で配信しない送信設定（`null`・`native`）のときは、送らず、警告のログだけを出す。
- メールは件数だけ（日付・方向・状態の種類・件数・確認した日時）。便名・時刻・自由記述は載せない。ログにも出さない。
- 同じ日・同じ方向・同じ状態で、通知した件数を超えたときだけ送る。通知した件数は、当日分の運航情報の DB（tmpfs）に持つので、日付が変わるか、コンテナが止まると（作り直し・再起動・異常終了・VPS の再起動）消える（その日のうちに止まった後は、同じ通知がもう一度出ることがある）。
- 送信に失敗しても、運航状況の取得は失敗にならない。次の取得（2分後）で再試行する。ログは `tkn-operation-sync` に、種類だけが出る。メールは、両方向の取得と保存が終わってから送る（送信は、メールサーバーの応答を待つ。送信の待ち時間の上限は、PHP の既定の 60 秒を超えない前提で、未確認。止まっているときは、取得の間隔が最大で約 2 分延びる）。
- 運営者が手で `app:operation:sync` を実行して、cron の実行と重なると、同じ通知が 2 通出ることがある（通知した件数は、小さい値に戻らない）。
- **通知は補助。** ODPT に載らない欠航や、自由記述だけで届く遅れは、通知されない。通知が来ないことは、欠航がないことの証拠ではない。

有効にする手順（`compose.prod.yml` が変わるので、VPS のファイルを置き直す。上記「デプロイ」の 3）：

1. このコミットのイメージを入れる（`.env.production` の `APP_IMAGE` を新しい SHA にして、`dc pull && dc up -d --wait`）。この時点では無効のままで、動作は変わらない。
2. 送信の経路を確かめる：`/contact` から 1 通送り、運営者の宛先に届くことを確かめる（宛先・送信元・送信設定が通知と共通）。
3. `.env.production` に `OPERATION_ALERT_ENABLED=1` を入れて、`dc up -d`（`restart` では変わらない）。
4. コンテナが healthy になること（起動時のデプロイ前チェック `app:check-deploy-config` が通ること）と、`/health/operation` が `ok` のままであることを確かめる。

通知だけを止めるには、`OPERATION_ALERT_ENABLED` を空にして `dc up -d` する（運航状況の表示は止まらない）。

**有効化の記録：** 2026-12-09 17:27（日本時間）に本番で有効にした（運営者の指示）。イメージは `123f758`（PR #82）。手順 2 の `/contact` の送信は、運営者の受信箱に届いた。有効化の直後（17:28）に、運航情報は `ok` で、通知の対象になる状態は出発・到着とも 0 件、通知関連の警告・エラーのログは 0 件だった。**通知のメールそのものは、まだ1通も送られていない**（対象の状態が出ていないため）。コンテナの作り直しで、運航状況は約 3 分、「運航状況未確認」に戻った。

**未確認：** 通知のコードで実際にメールが届くことは、欠航などの状態が出るまで確かめられない（自動テストは、通知の判定・件数・本文・失敗時の挙動を確かめる。送信の経路は、手順 2 の `/contact` で確かめる）。

### 欠航が出た日の確認（`specs/001-flight-operation-status/tasks.md` T042）

欠航が出たことを知る仕組みはない（仕様 FR-027）。運営者が気づいた日に、**当日中に**行う（運航情報は当日分だけで、日付が変わると消える）。

1. 画面（`/` の出発・到着）で、欠航の便の表示を見る。写真かメモで、表示された文言を残す（便名は記録しない）。
2. 本番の運航情報の状態値の件数を見る。便名・時刻・本文は出さず、状態値と、自由記述の有無の件数だけを出す：

   ```php
   <?php
   $p = new PDO('sqlite:/var/www/html/var/operation/operation.db');
   foreach ($p->query('SELECT direction, service_date, fetched_at, operations FROM operation_snapshot') as $r) {
       $ops = json_decode($r['operations'], true);
       $c = [];
       foreach ($ops as $o) {
           $k = ($o['status'] ?? 'NONE').' | text:'.(($o['textJa'] ?? '') !== '' ? 'y' : 'n').' summary:'.(($o['summaryJa'] ?? '') !== '' ? 'y' : 'n');
           $c[$k] = ($c[$k] ?? 0) + 1;
       }
       echo $r['direction'], ' ', $r['service_date'], ' fetched ', $r['fetched_at'], ' n=', count($ops), "\n";
       ksort($c);
       foreach ($c as $k => $n) { echo "  $n  $k\n"; }
   }
   ```

   上を手元の `summary.php` に保存し（リポジトリには入れない）、`ssh <VPS> 'cd /opt/tokunoshima-flight-info && docker compose -f compose.prod.yml --env-file .env.production exec -T -u www-data app php' < summary.php` で実行する（`< /dev/stdin` の取り合いを避けるため、`ssh` の標準入力にファイルを渡す）。終わったら `summary.php` を消す。読み取りだけで、DB は変えない。
3. 見るもの：欠航の便の状態値（`Cancelled` のはず。ほかの値なら、状態の対応表にない値の扱い）、状態値と画面の表示が合っているか、理由が入る項目（自由記述・要約の有無）。全便欠航なら、応答が空になるか（U-2）。
4. 食い違い（欠航なのに「欠航」と出ない、定刻と読める表示が出る）があれば、上の「運航情報の表示をすぐに止める」で止める（FR-025）。欠航のしやすさが有効なら、`OUTLOOK_ENABLED` も空にし、欠航の定義（`OUTLOOK_CANCELLED_STATUSES`）を見直す。誤った定義で数えた日があれば（今月分を含む。月が終わると表示に加わる）、`app:outlook:purge` で集計を全部消す（月ごとには消せない。正しい月も消える。運航状況を止めても、すでに数えた値は残る）。見直した後にもう一度有効にするときは、`tasks.md` の T034 をやり直す。
5. 要点（状態値、項目の有無、件数、画面の文言との一致）を `docs/data-source-verification.md` に書き、U-1（と分かれば U-2・U-3）を更新する。生データは保存しない。便名は書かない。日付が変わる前に確認を終える。

## 時刻表の自動公開を有効にする

`docs/data-source-verification.md` §7 手順 7「照合なしの自動公開」。

1. `TIMETABLE_AUTO_PUBLISH` を渡す `compose.prod.yml` のコミットを入れる（上の「リリース（デプロイ）の手順」の 3）。
2. `.env.production` に `TIMETABLE_AUTO_PUBLISH=1` を書き、`dc up -d --wait` でコンテナを作り直す（`restart` では変わらない）。
3. 確かめる：照合済みの期間より後の日付の `/flights?date=` に便が出る。`/about` `/sources` が「自動で表示」になっている。`/health` が `ok`。
4. 実施した日時を `docs/data-source-verification.md` に書く。

戻すときは、`TIMETABLE_AUTO_PUBLISH` を空にして `dc up -d --wait` し、同期を1回実行する。

## アクセス解析と Search Console を有効にする

アカウントの操作は運営者が行う。

1. Google アナリティクスでプロパティと「ウェブ」のデータストリーム（`https://flight.isl-mentor.com`）を作り、測定 ID を控える。「拡張計測機能」はオフにする（スクロールやフォーム操作の送信を `/about` の「アクセス解析」に書いていないため。オンにするときは、先に説明を直す）。
2. `GA_MEASUREMENT_ID` を渡す `compose.prod.yml` と、そのイメージを入れる（上の「リリース（デプロイ）の手順」の 3）。
3. `.env.production` に `GA_MEASUREMENT_ID=G-XXXXXXXXXX` を書き、`dc up -d --wait` でコンテナを作り直す（`restart` では変わらない）。
4. 確かめる：`/` のソースに `googletagmanager.com/gtag/js` がある。`/about` に「アクセス解析」がある。アナリティクスのリアルタイムに自分のアクセスが出る。
5. Search Console で「URL プレフィックス」のプロパティ `https://flight.isl-mentor.com/` を追加する。親ドメイン（`isl-mentor.com`）のドメイン プロパティを確認済みの Google アカウントなら、所有権は DNS のレコードで自動で確認される。確認の状態を保つため、その DNS のレコードは消さない。

本番では、2026-12-10 18:45 JST に `GA_MEASUREMENT_ID` を設定した。`/`・`/about`・`/sources`・`/contact` にタグが出ること、Chrome で `page_view` が送信されること、アナリティクスのリアルタイムにアクセスが出ること、Cookie をすべて無効にした Chrome では送信されないこと（`/about` の説明のとおり）を確認した。Search Console も同日に追加し、所有権は DNS で自動確認された。

## 監視

`.github/workflows/monitor.yml` が、1時間おきに `https://flight.isl-mentor.com/health` を呼び、200 でなければ（60秒おきに3回試して）実行を失敗にする。時刻表を表示できる期間の終わりの予告は、`.github/workflows/expiry-notice.yml` が1日1回（09:23 JST）確かめ、`expiring` なら失敗にする（予告を毎時の失敗にすると、14日間、他の異常が埋もれるため）。運航情報は `.github/workflows/operation-monitor.yml` が、`/health/operation` を日本時間 07:17〜20:17 の毎時に呼び、同じように 200 でなければ失敗にする（時刻表の失敗と通知を分けるため。時間帯は運営者決定、2026-12-01）。

| `status` | HTTP | 意味と対応 |
| --- | --- | --- |
| `not_published` | 200 | 時刻表のゲートを設定していない。**この間は、同期の停止を検知しない**。自動公開では、この状態にならない（初回の同期の前は `suspended`） |
| `ok` | 200 | 両方向とも公開中で、最終取得が警告の閾値以内 |
| `expiring` | 200 | 公開している期間の終わりまで14日以内（運営者決定、2026-11-30）。ゲートのとき：次の期間を照合する（`docs/data-source-verification.md` §7「照合し直す流れ」）。自動公開のとき：便がある日が途切れず続くのがそこまで。ODPT のデータの期限や欠けを確かめる |
| `stale` | 503 | 最終取得が警告の閾値を超えた。同期のログを見る |
| `suspended` | 503 | ある方向の時刻表を出していない。同期のログを見る。共通：公開停止の閾値超過、未取得、閾値が無効、手で外した。ゲートのとき：(a) で外れた、照合済みの期間が終わった。自動公開のとき：今日以降に便があるデータがない |
| `error` | 503 | DB を読めない |

- 上の表は `/health`（時刻表だけ）のもの。運航情報は `/health/operation` が別に返す（`status` が `disabled`・`ok`・`stale` と、方向ごとの `status`・`fetchAgeSeconds`）。**それぞれの HTTP ステータスは、もう一方の状態で変わらない。**

  | `/health/operation` の `status` | HTTP | 意味と対応 |
  | --- | --- | --- |
  | `disabled` | 200 | 無効 |
  | `ok` | 200 | 両方向に、有効期限内の情報がある |
  | `stale` | 503 | どちらかの方向に、有効期限内の情報がない（取得の失敗、空の応答、期限切れ、読めない、設定が不正）。運航情報の同期のログ（`tkn-operation-sync`）を見る |

- 時間帯の外（日本時間 20:17 より後、07:17 より前）の取得の停止は、次の朝の実行まで気づかない。遅れて時間帯の後まで運航する便の間の停止も、通知されない。**未確認：** 提供元の夜間の応答の鮮度と、日付の切り替わり直後の応答は観測していない。観測の後に時間帯を見直す。
- 監視は1時間おきなので、短い停止は見逃す。
- 応答には方向ごとの状態と、最終取得からの経過秒数だけを出す。時刻表と運航情報の内容は出さない。
- コンテナの `HEALTHCHECK` は `/about` のまま（データが古いだけで再起動させないため）。
- **限界（GitHub の公式文書、2026-11-30 確認）：** 定期実行は遅れることがあり、負荷が高いと実行されないこともある。公開リポジトリでは、60日間リポジトリに動きがないと定期実行が自動で止まる。通知の宛先は、文書によって「ワークフローを作った利用者」「cron の記述を最後に変えた利用者」と書かれている。手動で実行した失敗の通知は運営者に届いた（2026-11-30）。**定期実行の失敗の通知は、2026-12-09 に確かめた**（必ず失敗する使い捨てのワークフローを `main` に置き、15:45 JST の最初の定期実行の失敗で、運営者に通知が届いた。ワークフローは使い捨てで、確認後に削除する PR #72 を出した）。通知の宛先が、ワークフローを作った人か cron を最後に変えた人かは、切り分けていない。

週1回の同期ログの確認のときに、3つのワークフローが止まっていないこと（Actions の画面の最後の実行日時）も見る。

## 公開前の確認

公開には2つの段階がある。この一覧はデプロイに関わるものだけで、時刻表の公開の可否は `docs/data-source-verification.md` §10「公開前の確認事項」のすべてを満たしてから決める（デプロイに関わらない項目は、一部を除きここに含めていない）。

**DNS を向けて certbot を実行した時点で、サイトはインターネットから見える。** **このサイトは、2026-11-30 に一般に公開した**（運営者の判断。その時点では時刻表は公開していない。上記「初回の準備」の 6。時刻表は同日のうちに公開した。下記「時刻表の公開」）。下記の未チェックの項目と、実機での表示の確認は、公開の後に残っている。

スモークテスト（`scripts/verify-prod.sh`、CI で毎回）が確かめること：設定が空・`APP_ENV` が prod でないときにコンテナが起動しない、起動して healthy になる、各ページが 200・不正な日付が 400、404 の画面に例外が出ない、`.env` などが配信されない、`APP_ENV`・`SYMFONY_TRUSTED_PROXIES` が PHP に届く、SQLite のファイルが www-data 所有で migrate 済み、再起動しても起動する、運航情報が既定で無効（`/health/operation` も `disabled`）、`var/operation` が tmpfs で www-data が DB を作れて、バックアップするボリュームに入らず、作り直すと消える、有効で ODPT のキーがないとデプロイ前チェックが失敗する。**スモークテストは、本番の VPS・ホスト nginx・実際のメール送信を確かめない。**

### Phase 1 MVP の公開の確認（2026-11-30 に公開済み。`docs/data-source-verification.md` §10 の 8）

- [x] 本番のコンテナが、本番と同じ環境変数で healthy になっている（2026-11-30 確認。コミット `4fa0b5a` のイメージ。`APP_ENV=prod`、`APP_DEBUG=0`、`ODPT_CONSUMER_KEY` は、この確認の時点では空。問い合わせの差出人は isl-mentor と共有）
- [x] 本番のコンテナから `/contact` で実際に 1 通送り、運営者の受信先に届く（2026-11-27 の初回デプロイで 1 通届いた）
- [x] 本番で 400・404・405・500 の画面に例外の内容が出ず、非公式の旨・公式運航情報の案内文（社名・JAL へのリンク・URL なし）・ODPT のクレジットが出る（500 は `docs/data-source-verification.md` の Issue #34 の項）。400・404・405 は 2026-11-30 に VPS の `127.0.0.1` で確認した。500 は本番では確かめず、本番の経路を通すテスト（Issue #34）で代える（運営者決定、2026-11-30）
- [x] ホスト nginx の 502・503・504 で、静的な日本語の画面が返る（下記「502・503・504 の画面」。文言は運営者が確認済み。vhost を置いた後、certbot の前に確かめる。2026-11-30 に 502 を確認。503・504 は起こしていない。文言は、確認の後に案内文の社名を外した）
- [x] （DNS・certbot の後でないと確かめられない）ホスト nginx 経由で、HTTPS で表示され、`/contact` の送信回数の枠が利用者ごとに分かれる（接続元が区別される）。HTTPS の表示は 2026-11-30 に VPS と運営者以外の接続元の扱い（403）まで確認した。送信回数の枠は、公開の後に2つの接続元で分かれることを確認した（2026-11-30。空の内容で送り、メールは送っていない）
- [x] `/contact` の文言を運営者が確認した（2026-11-30、文言の一覧で確認）
- [x] 問い合わせの差出人の扱いを運営者が決めた（2026-11-30 に、切り替えは公開の条件にしないと決めた。2026-12-10 に、切り替えず共有すると決めた。下記「問い合わせの差出人」）
- [x] マイグレーションを本番の DB に初めて実行するとき、中断条件（`Version20261112045922` は、1日単位でない行があると中断する）に当たらない（2026-11-27 の初回デプロイでコンテナが healthy になった。`bin/release` が失敗すると起動しない）
- [x] 本番の `timetable_gate_version` が空：`dc exec -T app sqlite3 /var/www/html/var/data/tkn.db "select count(*) from timetable_gate_version"` が 0（確認専用のコマンドは作っていない。2026-11-30 に 0 を確認）

### 時刻表の公開（2026-11-30 に公開済み）

2026-11-30 02:52 JST に、ゲートの版 1（照合済みの期間 2026-11-30〜2027-01-04）を設定して公開した。イメージはコミット `8e5ee2d`。

- [x] `docs/data-source-verification.md` §7 手順 6 の判定が Go である（公式時刻表との照合）。**Go の前は、本番に `ODPT_CONSUMER_KEY` を設定しない。** Go の後の順序は、キーを設定してコンテナを作り直す → 同期を実行して時刻表を保存する → `app:timetable:gate set`
- [x] 本番イメージで golden test（`ComparedItemsHasherTest`）が通る（イメージには `tests/` を入れていない。本番に出すイメージのコミットで、CI の `ComparedItemsHasherTest` が成功していることで代える。運営者決定、2026-11-30）
- [x] 同期のログの保存先・保存期間、cron の間隔を決めた（保存先は VPS の syslog、間隔は1日1回。運営者決定、2026-11-30。保存期間は未決定で、公開の条件にしない。運営者決定、2026-11-30）
- [x] 監視の失敗の通知が運営者に届くことを確かめた（確かめずに公開する場合は、運営者がそう決めたことを書く）。手動で実行した監視の失敗の通知は、運営者に届いた。定期実行の失敗の通知は確かめずに公開した（運営者決定、2026-11-30）が、2026-12-09 に確かめた（上記「監視」の限界）
- [x] 順序：キーを設定 → 同期 → `app:timetable:gate set` → cron を登録 → `/health` が `ok` になることを確かめる（2026-11-30 に実施。cron は毎日 05:30 JST。登録した行を一度実行し、syslog に記録が出ることを確かめた）

## 未決定（この手順でもまだ決めていない）

- VPS の構成、ポート（8003 は例。運営者に未確認）
- 自動デプロイ（SSH）を作るか
- 同期ログの保存期間（`docs/data-source-verification.md` §2 手順 9）
- ODPT へ要求を送らずに、キーが消えたことを確かめる方法（同 手順 4）。「`ODPT_CONSUMER_KEY` を消す」は、確かめる方法が決まるまで、確認済みとは言えない
- 1台・同じコンテナの前提が崩れたときの、ロックの保存先
- `healthy` でなくなったことを知らせる監視（外からは下記「監視」の `/health` の定期実行で気づく。コンテナの `healthy` 自体を知らせる仕組みはない。nginx・php-fpm が落ち続けた場合、コンテナは終了して再起動される（`exit-on-fatal`。スモークテストで確認）が、再起動を繰り返す間は 502 が続く）
- ホスト nginx のホスト名の固定（`trusted_hosts` はアプリ側の設定で、今は未設定）、コンテナのメモリの上限（`mem_limit`。必要な量は未確認）
- GHCR に push するイメージは、CI のスモークテストで試したビルドとは別のビルド（ベースイメージのタグ `php:8.4.27` と `composer:2.9` は digest で固定していない）。試したイメージそのものを push する形にするかは未決定
- GHCR の public なパッケージの、`org.opencontainers.image.source` ラベルでのリポジトリとの紐づけ（未確認）
- `sh` の `bin/release` と entrypoint が、本番のイメージ（Alpine の busybox）で動くことは、スモークテストで確かめた。VPS 上の実行ユーザーと権限は未確認

## 問い合わせの差出人（isl-mentor と共有）

isl-mentor と同じさくらのアドレスと認証情報を使い回す。本サイト専用のアドレスは作らない（運営者決定、2026-12-10。Issue #45。2026-11-19 の「当面は使い回し、後で切り替える」という方針を改めた）。

- 送信の認証情報と送信枠は、isl-mentor と共有になる。兄弟サイトとはデプロイを独立させる方針（CLAUDE.md §1）の例外。
- パスワードを変えるときは、両方のサイトの設定を直す。本サイトは、VPS の `.env.production` の `MAILER_DSN` を直して `dc up -d`（コンテナを作り直すと、運航状況のデータが消え、次の取得まで「運航状況未確認」になる）。直した後に `/contact` から 1 通送って、届くことを確かめる。運航状況の通知メールも、同じ設定を使う。
- 契約のプランの送信上限は未確認。
