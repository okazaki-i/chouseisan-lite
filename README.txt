日程調整ミニアプリ（PHP + SQLite）
====================================

■ 動作要件
- PHP 7.2.4以降（PHP 7.2系に対応）
- PDO_SQLITE 拡張（必須）
- Apache 2.4（または同等のWebサーバー）
- Webサーバー実行ユーザーによる data/ への書き込み権限
- HTTPSでの運用を推奨

※ Ubuntu 18.04標準のSQLite 3.22系でも動くよう、回答の更新にSQLite 3.24以降のUPSERT構文を使用していません。
※ PHP 7.2ではSameSite属性をPHPのセッションオプションで設定できないため、PHP 7.2互換のセッションCookie設定を使用します。

■ ZIPに含まれるファイル
  index.php       日程調整アプリ本体
  guide.php       参加者向け「使い方・回答方法」ページ（ブラウザから閲覧可能）
  README.txt      管理者向けインストール・運用説明
  data/.htaccess Apacheからdataディレクトリへの直接アクセスを拒否

■ Ubuntu 18.04 + Apache + PHP 7.2 のインストール例

1. PHPのバージョンと拡張を確認
     php -v
     php -m | grep -Ei 'PDO|sqlite'
   PDO と pdo_sqlite が表示されることを確認してください。

2. 必要なパッケージをインストール
   すでにPHP 7.2.4が導入済みでも、SQLite拡張がなければ追加します。
     sudo apt update
     sudo apt install php7.2-sqlite3 unzip
   Apacheのmod_phpでPHPを動かす構成で、連携モジュールが未導入の場合：
     sudo apt install libapache2-mod-php7.2
     sudo a2enmod php7.2
   PHP-FPM構成の場合は mod_php を追加せず、php7.2-fpm とApacheの連携設定を使用してください。

3. ZIPをWeb公開ディレクトリに展開
   ZIPファイルをサーバーへ転送した後、例として次のように展開します。
     sudo mkdir -p /var/www/html/chouseisan-lite
     sudo unzip chouseisan-lite-verified.zip -d /var/www/html/
   展開後、次の構成になることを確認します。
     /var/www/html/chouseisan-lite/index.php
     /var/www/html/chouseisan-lite/guide.php
     /var/www/html/chouseisan-lite/README.txt
     /var/www/html/chouseisan-lite/data/.htaccess

   ※ ZIP内に chouseisan-lite/ ディレクトリが含まれています。既存ディレクトリに上書きする場合は、先にバックアップしてください。

4. dataディレクトリの書き込み権限を設定
   Ubuntu 18.04のApache実行ユーザーは通常 www-data です。
     sudo chown -R root:www-data /var/www/html/chouseisan-lite
     sudo chown www-data:www-data /var/www/html/chouseisan-lite/data
     sudo chmod 750 /var/www/html/chouseisan-lite/data
   PHP-FPMで別の実行ユーザーを指定している場合は、そのユーザーに合わせてください。

5. Apacheを再起動
   mod_phpの場合：
     sudo systemctl restart apache2
   PHP-FPMの場合：
     sudo systemctl restart php7.2-fpm
     sudo systemctl restart apache2

6. ブラウザでアクセス
   アプリ：
     https://サーバー名/chouseisan-lite/index.php
   参加者向け使い方：
     https://サーバー名/chouseisan-lite/guide.php

   index.phpの画面下部にも「使い方・回答方法」リンクが表示されます。

■ 参加者向けの使い方ページ
- guide.php は参加者がログインせずに閲覧できる説明ページです。
- 回答入力の手順、○・△・×の意味、左クリック、右ドラッグ、保存、回答変更時の注意を説明します。
- 参加者にはイベントの参加者用URLを送り、必要に応じて guide.php のURLも案内してください。

■ 機能・仕様
- イベント名と候補日程（1行に1候補、最大60件）を登録
- イベントごとに参加者用URLを発行
- 名前を入力し、候補日程ごとに ○・△・×・未入力 を保存
- 同じイベントで同じ名前を再入力すると、その人の回答を上書き
- 全員の回答一覧は「候補日程が縦、参加者が横」の表で表示
- 自分の回答入力も「候補日程が縦、回答欄が横」の表で表示
- 左クリックで1セル入力、右ボタンを押しながらドラッグで複数セルを一括入力
- イベント作成時に管理用URLを発行。管理用URLでのみイベント削除が可能
- イベント削除時は回答データも明示的に削除
- SQLiteを使用するためMySQLは不要

■ 操作
- 左クリック：選択中の記号を1セルに入力
- 右ボタンを押しながらドラッグ：通過した複数セルに選択中の記号を入力
- ○・△・×・消去ボタン：入力する記号を切り替え
- 回答保存：名前と回答を保存
- 同じ名前で再回答：その名前の既存回答を上書き
- 管理用URL：イベント削除ボタンを表示。削除時は確認ダイアログを表示

■ 管理用URLについて（重要）
イベント作成直後の管理用URLには秘密の管理トークンが含まれます。管理用URLは作成者だけで保管し、参加者には画面の「URLをコピー」で得られる参加者用URLだけを共有してください。管理用URLを紛失すると、この簡易版では削除権限を回復できません。管理用URLが漏れると第三者にイベントを削除される可能性があります。

■ 注意・未実装
- 参加者用URLを知っている人はイベントと回答を閲覧できます。機密情報を含む予定には使わないでください。
- 参加者本人の認証はありません。同じ名前を入力すれば回答を上書きできます。
- 回答者単位の削除、イベント名・候補日程の編集、締切、CSV出力、管理者アカウント、バックアップ機能はありません。
- 右ドラッグはマウス操作を想定しています。タッチ端末ではセル単位入力を利用してください。
- 公開運用前にHTTPS、定期バックアップ、アクセス制限、レート制限等を検討してください。

■ 既存データについて
既存の data/schedule.sqlite がある場合、同じ場所に置いたまま index.php を更新してください。既存のイベント・回答テーブルを利用し、管理トークン列がない古いDBには自動で列を追加します。更新前に schedule.sqlite のバックアップを取ってください。
