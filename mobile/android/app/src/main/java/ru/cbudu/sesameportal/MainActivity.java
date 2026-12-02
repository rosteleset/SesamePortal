package ru.cbudu.sesameportal;

import android.animation.Animator;
import android.animation.AnimatorListenerAdapter;
import android.net.TrafficStats;
import android.net.Uri;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.util.Log;
import android.view.View;
import android.view.ViewGroup;
import android.webkit.CookieManager;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import android.webkit.WebView;
import android.widget.FrameLayout;
import android.widget.ImageView;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.Toast;

import androidx.activity.OnBackPressedCallback;

import com.getcapacitor.Bridge;
import com.getcapacitor.BridgeActivity;
import com.getcapacitor.BridgeWebChromeClient;
import com.getcapacitor.BridgeWebViewClient;
import com.getcapacitor.WebViewListener;

import java.util.Locale;
import java.util.Map;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.atomic.AtomicBoolean;
import java.util.concurrent.atomic.AtomicLong;

/**
 * Нативная обёртка портала SesamePortal поверх WebView (Capacitor).
 *
 * Поверх стандартного моста Capacitor:
 *  - полноэкранное видео: свой WebChromeClient с onShowCustomView/onHideCustomView
 *    (в дефолтной реализации Capacitor оно отключено), остальное — от BridgeWebChromeClient
 *    (диалоги JS, разрешения камеры/микрофона, выбор файлов);
 *  - нативная стартовая заставка до первой загрузки страницы;
 *  - кнопка «назад»: назад по истории браузера, на главном экране — свернуть приложение;
 *  - перехват скачиваний (видео/архив) с сессионными куками в «Загрузки»;
 *  - офлайн-страница «сервер недоступен» — через server.errorPath в конфиге Capacitor;
 *  - PWA-режим: WebView сообщает display-mode=browser, поэтому стили портала под
 *    @media (display-mode: standalone) (гамбургер-меню, выдвижной сайдбар, плеер)
 *    не применялись — хук SHELL_MODE_JS включает их, как в установленном PWA.
 */
public class MainActivity extends BridgeActivity {

    private static final String SPLASH_BG = "#121212";

    /**
     * Включает PWA-поведение портала внутри WebView:
     *  1) matchMedia("(display-mode: …)") всегда matches=true — по этому условию
     *     работает JS портала (fullscreen-плеер при повороте, скрытие баннера
     *     установки PWA);
     *  2) разворачивает CSS-правила @media (display-mode: standalone), сохраняя
     *     остальные условия (max-width, orientation), — по ним свёрстан мобильный
     *     интерфейс (кнопка «Меню», fixed-сайдбар, сетка событий плеера).
     * Выполняется на каждой навигации (guard __sesameShell — от дублей).
     */
    private static final String SHELL_MODE_JS =
        """
        (function(){
          if(window.__sesameShell){ if(window.__sesameShell.css) window.__sesameShell.css(); return; }
          var api={}; window.__sesameShell=api;
          try{
            var orig=window.matchMedia.bind(window);
            window.matchMedia=function(q){
              var m=orig(q);
              if(q && q.indexOf('display-mode')!==-1){
                try{ Object.defineProperty(m,'matches',{configurable:true,get:function(){return true;}}); }catch(e){}
              }
              return m;
            };
          }catch(e){}
          function expand(rules){
            var s='';
            if(!rules) return s;
            for(var i=0;i<rules.length;i++){
              var r=rules[i];
              if(r.type===4){
                var c=(r.media&&r.media.mediaText)||'';
                if(c.indexOf('display-mode')!==-1){
                  var parts=c.split(' and '), kept=[];
                  for(var j=0;j<parts.length;j++){
                    var t=parts[j].replace(/^\\s+|\\s+$/g,'');
                    if(t && t.indexOf('display-mode')===-1) kept.push(t);
                  }
                  var inner=expand(r.cssRules);
                  if(!inner) continue;
                  s+=(kept.length ? '@media '+kept.join(' and ')+'{'+inner+'}' : inner)+'\\n';
                } else {
                  s+=r.cssText+'\\n';
                }
                continue;
              }
              s+=r.cssText+'\\n';
            }
            return s;
          }
          api.css=function(){
            try{
              var out='';
              var ss=document.styleSheets;
              for(var i=0;i<ss.length;i++){
                var rules=null;
                try{ rules=ss[i].cssRules; }catch(e){ continue; }
                if(!rules) continue;
                for(var k=0;k<rules.length;k++){
                  var r=rules[k];
                  if(r.type===4){
                    var c=(r.media&&r.media.mediaText)||'';
                    if(c.indexOf('display-mode')!==-1) out+=expand([r]);
                  }
                }
              }
              if(!out){ try{ console.log('[shell] css: nothing found, sheets=' + ss.length); }catch(e){} return; }
              var el=document.getElementById('__sesameShellStyles');
              if(!el){
                el=document.createElement('style');
                el.id='__sesameShellStyles';
                (document.head||document.documentElement).appendChild(el);
              }
              el.textContent=out;
              try{ console.log('[shell] css applied: ' + out.length + ' bytes'); }catch(e){}
            }catch(e){ try{ console.log('[shell] css error: ' + e); }catch(e2){} }
          };
          api.css();
          try{ console.log('[shell] hook installed'); }catch(e){}
          if(document.readyState==='loading'){
            document.addEventListener('DOMContentLoaded',function(){ api.css(); });
          }
          window.addEventListener('load',function(){ api.css(); });
        })();
        """;

    private View splashView;
    private View customView;
    private WebChromeClient.CustomViewCallback customViewCallback;
    private final ExecutorService downloadExecutor = Executors.newSingleThreadExecutor();

    /** Ждём первый фрагмент видео после загрузки страницы DVR-плеера. */
    private final AtomicBoolean mediaWatchArmed = new AtomicBoolean(false);
    private final AtomicLong mediaWatchArmedAt = new AtomicLong(0L);
    private final Handler mediaHandler = new Handler(Looper.getMainLooper());
    private long mediaExpectedBytes = 0L;
    private long mediaBaselineRx = 0L;
    private int mediaPollAttempts = 0;
    private WebView mediaWatchView = null;
    private static final long MEDIA_WATCH_TTL_MS = 45000L;
    private static final String MEDIA_TAG = "SesamePlayer";
    /** Меньше этого фрагмент считаем служебным (init-сегмент fMP4 ~1 КБ). */
    private static final int MIN_MEDIA_BYTES = 262144;
    private static final int MEDIA_POLL_INTERVAL_MS = 120;
    private static final int MEDIA_POLL_MAX = 400;
    /** Между готовым фрагментом и первым кадром — доли секунды. */
    private static final long FIRST_FRAME_DELAY_MS = 900L;

    @Override
    public void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);

        // Сессия портала: куки WebView сохраняются между запусками.
        CookieManager cookieManager = CookieManager.getInstance();
        cookieManager.setAcceptCookie(true);
        cookieManager.setAcceptThirdPartyCookies(getBridge().getWebView(), true);

        WebView webView = getBridge().getWebView();

        showSplash();
        setupFullscreenVideo(webView);
        setupDownloadListener(webView);
        setupPlayerFirstFrameWatch(webView);
        setupBackButton();
    }

    // region Стартовая заставка

    private void showSplash() {
        splashView = buildSplashView();
        FrameLayout decor = (FrameLayout) getWindow().getDecorView();
        decor.addView(splashView, new FrameLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT,
            ViewGroup.LayoutParams.MATCH_PARENT));

        // Убираем заставку, как только загрузилась страница портала (или офлайн-страница),
        // и включаем PWA-режим на каждой навигации.
        getBridge().addWebViewListener(new WebViewListener() {
            @Override
            public void onPageStarted(WebView webView) {
                injectShellMode(webView);
            }

            @Override
            public void onPageCommitVisible(WebView view, String url) {
                injectShellMode(view);
            }

            @Override
            public void onPageLoaded(WebView webView) {
                runOnUiThread(() -> hideSplash());
                // Стили загружены — применяем PWA-правила окончательно.
                injectShellMode(webView);
            }
        });
    }

    private void injectShellMode(WebView webView) {
        try {
            webView.evaluateJavascript(SHELL_MODE_JS, null);
        } catch (Exception ignored) {
            // Страница могла смениться — не критично, повторим на следующей навигации.
        }
    }

    private View buildSplashView() {
        LinearLayout layout = new LinearLayout(this);
        layout.setOrientation(LinearLayout.VERTICAL);
        layout.setGravity(android.view.Gravity.CENTER);
        layout.setBackgroundColor(android.graphics.Color.parseColor(SPLASH_BG));

        ImageView icon = new ImageView(this);
        icon.setImageResource(R.mipmap.ic_launcher);
        int iconSize = (int) (96 * getResources().getDisplayMetrics().density);
        layout.addView(icon, new LinearLayout.LayoutParams(iconSize, iconSize));

        ProgressBar spinner = new ProgressBar(this);
        int spinnerSize = (int) (32 * getResources().getDisplayMetrics().density);
        int margin = (int) (24 * getResources().getDisplayMetrics().density);
        LinearLayout.LayoutParams spinnerParams = new LinearLayout.LayoutParams(spinnerSize, spinnerSize);
        spinnerParams.topMargin = margin;
        layout.addView(spinner, spinnerParams);

        return layout;
    }

    private void hideSplash() {
        if (splashView == null || splashView.getVisibility() == View.GONE) {
            return;
        }
        splashView.animate()
            .alpha(0f)
            .setDuration(250)
            .setListener(new AnimatorListenerAdapter() {
                @Override
                public void onAnimationEnd(Animator animation) {
                    if (splashView != null) {
                        splashView.setVisibility(View.GONE);
                    }
                }
            })
            .start();
    }

    // endregion

    // region Первый кадр DVR-плеера

    /**
     * Плеер DVR живёт в кросс-доменном iframe: из JS портала момент появления
     * первого кадра не виден, поэтому заглушка «Буферизация потока» висит по
     * таймеру. Зато WebView видит сетевые запросы iframe: ловим запрос первого
     * видеофрагмента HLS и следим за фактическим приёмом байт. Фрагмент получен
     * — сообщаем странице, и заглушка убирается по факту загрузки, а не по
     * часам. Сам трафик не перехватываем: видео грузит штатный WebView.
     */
    private void setupPlayerFirstFrameWatch(WebView webView) {
        Bridge bridge = getBridge();
        if (bridge == null) return;
        if (bridge.getWebViewClient() instanceof DvrMediaWebViewClient) return;
        bridge.setWebViewClient(new DvrMediaWebViewClient(bridge));
    }

    private static boolean isPlayerPagePath(String path) {
        if (path == null) return false;
        String lower = path.toLowerCase(Locale.ROOT);
        // DVR отдаёт плеер как /<stream>/embed.html (см. AppViewerTrait::embedUrl).
        return lower.endsWith("/embed.html") || lower.endsWith("/player");
    }

    private static boolean isMediaFragmentPath(String path) {
        if (path == null || !path.startsWith("/dvr/")) return false;
        String lower = path.toLowerCase(Locale.ROOT);
        return lower.endsWith(".mp4") || lower.endsWith(".m4s") || lower.endsWith(".ts") || lower.endsWith(".aac");
    }

    private final class DvrMediaWebViewClient extends BridgeWebViewClient {

        DvrMediaWebViewClient(Bridge bridge) {
            super(bridge);
        }

        @Override
        public WebResourceResponse shouldInterceptRequest(WebView view, WebResourceRequest request) {
            Uri uri = request.getUrl();
            String path = uri != null ? uri.getPath() : null;
            if (isPlayerPagePath(path)) {
                // Плеер (пере)загрузился — ждём первый фрагмент видео.
                mediaWatchArmed.set(true);
                mediaWatchArmedAt.set(System.currentTimeMillis());
            } else if (isMediaFragmentPath(path) && mediaWatchArmed.get()
                    && System.currentTimeMillis() - mediaWatchArmedAt.get() < MEDIA_WATCH_TTL_MS) {
                long[] range = requestedRange(request);
                if (range != null && range[1] >= range[0] && range[1] - range[0] + 1 >= MIN_MEDIA_BYTES) {
                    startDownloadWatch(view, range[1] - range[0] + 1);
                }
            }
            return super.shouldInterceptRequest(view, request);
        }
    }

    /** Заголовок Range вида "bytes=1232-4071058" -> {start, end}; end = -1 если открыт. */
    private static long[] requestedRange(WebResourceRequest request) {
        for (Map.Entry<String, String> header : request.getRequestHeaders().entrySet()) {
            if (header.getKey() == null || !header.getKey().equalsIgnoreCase("range")) continue;
            String value = header.getValue();
            if (value == null) continue;
            int eq = value.indexOf('=');
            if (eq < 0) continue;
            String spec = value.substring(eq + 1).trim();
            int dash = spec.indexOf('-');
            if (dash <= 0) continue;
            try {
                long start = Long.parseLong(spec.substring(0, dash).trim());
                String endText = spec.substring(dash + 1).trim();
                long end = endText.isEmpty() ? -1L : Long.parseLong(endText);
                return new long[] { start, end };
            } catch (NumberFormatException ignored) {
                return null;
            }
        }
        return null;
    }

    /**
     * Фрагмент пошёл в WebView — считаем принятые приложением байты. Другого
     * способа узнать конец загрузки у кросс-доменного iframe нет.
     */
    private void startDownloadWatch(WebView view, long expectedBytes) {
        if (!mediaWatchArmed.compareAndSet(true, false)) return;
        mediaWatchView = view;
        mediaExpectedBytes = expectedBytes;
        mediaPollAttempts = 0;
        mediaBaselineRx = currentRxBytes();
        Log.i(MEDIA_TAG, "fragment download started, expect=" + expectedBytes);
        mediaHandler.removeCallbacks(mediaPoll);
        mediaHandler.postDelayed(mediaPoll, MEDIA_POLL_INTERVAL_MS);
    }

    private final Runnable mediaPoll = new Runnable() {
        @Override
        public void run() {
            long received = currentRxBytes() - mediaBaselineRx;
            if (received >= mediaExpectedBytes * 97 / 100) {
                Log.i(MEDIA_TAG, "fragment received, rx=" + received);
                notifyMediaReady(mediaWatchView, FIRST_FRAME_DELAY_MS);
                return;
            }
            if (++mediaPollAttempts > MEDIA_POLL_MAX) {
                Log.w(MEDIA_TAG, "fragment wait timeout, rx=" + received);
                return;
            }
            mediaHandler.postDelayed(this, MEDIA_POLL_INTERVAL_MS);
        }
    };

    private static long currentRxBytes() {
        long total = TrafficStats.getUidRxBytes(android.os.Process.myUid());
        if (total <= 0) total = TrafficStats.getTotalRxBytes();
        return total < 0 ? 0 : total;
    }

    private void notifyMediaReady(WebView webView, long delayMs) {
        if (webView == null) return;
        webView.postDelayed(() -> {
            try {
                webView.evaluateJavascript(
                    "window.sesamePlayerBuffering && window.sesamePlayerBuffering.mediaReady()", null);
            } catch (Exception ignored) {
                // страница могла смениться
            }
        }, delayMs);
    }

    // endregion

    // region Кнопка «назад»

    private void setupBackButton() {
        // Обработчик AppPlugin отключён в конфиге (disableBackButtonHandler),
        // здесь — единая логика: назад по истории, иначе свернуть приложение.
        getOnBackPressedDispatcher().addCallback(this, new OnBackPressedCallback(true) {
            @Override
            public void handleOnBackPressed() {
                WebView webView = getBridge().getWebView();
                if (webView != null && webView.canGoBack()) {
                    webView.goBack();
                } else {
                    moveTaskToBack(true);
                }
            }
        });
    }

    // endregion

    // region Полноэкранное видео

    private void setupFullscreenVideo(WebView webView) {
        webView.setWebChromeClient(new BridgeWebChromeClient(getBridge()) {
            @Override
            public void onShowCustomView(View view, CustomViewCallback callback) {
                if (customView != null) {
                    callback.onCustomViewHidden();
                    return;
                }
                customView = view;
                customViewCallback = callback;
                webView.setVisibility(View.GONE);
                FrameLayout decor = (FrameLayout) getWindow().getDecorView();
                decor.addView(customView, new FrameLayout.LayoutParams(
                    FrameLayout.LayoutParams.MATCH_PARENT,
                    FrameLayout.LayoutParams.MATCH_PARENT));
            }

            @Override
            public void onHideCustomView() {
                if (customView == null) {
                    return;
                }
                FrameLayout decor = (FrameLayout) getWindow().getDecorView();
                decor.removeView(customView);
                customView = null;
                webView.setVisibility(View.VISIBLE);
                if (customViewCallback != null) {
                    customViewCallback.onCustomViewHidden();
                    customViewCallback = null;
                }
            }
        });
    }

    // endregion

    // region Скачивание файлов

    private void setupDownloadListener(WebView webView) {
        webView.setDownloadListener((url, userAgent, contentDisposition, mimeType, contentLength) -> {
            if (!android.webkit.URLUtil.isNetworkUrl(url)) {
                // data:, blob: и прочее страница обрабатывает сама.
                return;
            }
            startDownload(url, userAgent, contentDisposition, mimeType);
        });
    }

    private void startDownload(String url, String userAgent, String contentDisposition, String mimeType) {
        String fileName = guessFileName(url, contentDisposition, mimeType);
        String cookies = CookieManager.getInstance().getCookie(url);

        if (android.os.Build.VERSION.SDK_INT >= android.os.Build.VERSION_CODES.Q) {
            // Android 10+ — через MediaStore Downloads, без разрешений.
            downloadToMediaStore(url, userAgent, cookies, fileName, mimeType);
        } else {
            // Android 9 и старше — через DownloadManager в «Загрузки».
            downloadViaDownloadManager(url, userAgent, cookies, fileName, mimeType, contentDisposition);
        }
    }

    private void downloadViaDownloadManager(String url, String userAgent, String cookies,
                                             String fileName, String mimeType, String contentDisposition) {
        try {
            android.app.DownloadManager.Request request =
                new android.app.DownloadManager.Request(android.net.Uri.parse(url));
            if (mimeType != null && !mimeType.isEmpty()) {
                request.setMimeType(mimeType);
            }
            request.addRequestHeader("Cookie", cookies == null ? "" : cookies);
            if (userAgent != null && !userAgent.isEmpty()) {
                request.addRequestHeader("User-Agent", userAgent);
            }
            request.setNotificationVisibility(android.app.DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
            request.setDestinationInExternalPublicDir(
                android.os.Environment.DIRECTORY_DOWNLOADS, fileName);
            request.setTitle(fileName);

            android.app.DownloadManager dm =
                (android.app.DownloadManager) getSystemService(android.content.Context.DOWNLOAD_SERVICE);
            if (dm != null) {
                dm.enqueue(request);
                toast("Скачивание начато: " + fileName);
            }
        } catch (Exception e) {
            toast("Не удалось начать скачивание: " + e.getMessage());
        }
    }

    private void downloadToMediaStore(String url, String userAgent, String cookies,
                                      String fileName, String mimeType) {
        toast("Скачивание: " + fileName);
        downloadExecutor.submit(() -> {
            java.net.HttpURLConnection connection = null;
            java.io.OutputStream out = null;
            try {
                java.net.URL u = new java.net.URL(url);
                connection = (java.net.HttpURLConnection) u.openConnection();
                connection.setConnectTimeout(15000);
                connection.setReadTimeout(300000);
                connection.setInstanceFollowRedirects(true);
                if (userAgent != null && !userAgent.isEmpty()) {
                    connection.setRequestProperty("User-Agent", userAgent);
                }
                if (cookies != null && !cookies.isEmpty()) {
                    connection.setRequestProperty("Cookie", cookies);
                }
                connection.connect();

                int code = connection.getResponseCode();
                if (code >= 400) {
                    throw new java.io.IOException("HTTP " + code);
                }

                String resolvedType = connection.getContentType();
                String finalMime = mimeType;
                if (finalMime == null || finalMime.isEmpty() || "application/octet-stream".equals(finalMime)) {
                    finalMime = resolvedType;
                }
                if (finalMime == null || finalMime.isEmpty()) {
                    finalMime = "application/octet-stream";
                }

                android.content.ContentValues values = new android.content.ContentValues();
                values.put(android.provider.MediaStore.Downloads.DISPLAY_NAME, fileName);
                values.put(android.provider.MediaStore.Downloads.MIME_TYPE, finalMime);
                values.put(android.provider.MediaStore.Downloads.IS_PENDING, 1);

                android.net.Uri uri = getContentResolver().insert(
                    android.provider.MediaStore.Downloads.EXTERNAL_CONTENT_URI, values);
                if (uri == null) {
                    throw new java.io.IOException("Не удалось создать запись в «Загрузках»");
                }

                out = getContentResolver().openOutputStream(uri);
                if (out == null) {
                    throw new java.io.IOException("Не удалось открыть поток записи");
                }
                byte[] buffer = new byte[64 * 1024];
                java.io.InputStream in = connection.getInputStream();
                int read;
                long total = 0;
                while ((read = in.read(buffer)) != -1) {
                    out.write(buffer, 0, read);
                    total += read;
                }
                out.flush();
                out.close();
                out = null;
                in.close();

                values.clear();
                values.put(android.provider.MediaStore.Downloads.IS_PENDING, 0);
                getContentResolver().update(uri, values, null, null);

                final long totalBytes = total;
                runOnUiThread(() -> toast("Скачано: " + fileName + " (" + totalBytes / 1024 + " КБ)"));
            } catch (Exception e) {
                final String message = e.getMessage() == null
                    ? e.getClass().getSimpleName() : e.getMessage();
                runOnUiThread(() -> toast("Ошибка скачивания: " + message));
            } finally {
                if (out != null) {
                    try { out.close(); } catch (java.io.IOException ignored) { }
                }
                if (connection != null) {
                    connection.disconnect();
                }
            }
        });
    }

    private String guessFileName(String url, String contentDisposition, String mimeType) {
        String name = null;
        if (contentDisposition != null) {
            String lower = contentDisposition.toLowerCase(java.util.Locale.ROOT);
            int idx = lower.indexOf("filename=");
            if (idx >= 0) {
                name = contentDisposition.substring(idx + "filename=".length()).trim();
                if (name.length() > 1 && name.startsWith("\"") && name.endsWith("\"")) {
                    name = name.substring(1, name.length() - 1);
                }
            }
        }
        if (name == null || name.isEmpty()) {
            name = android.webkit.URLUtil.guessFileName(url, contentDisposition, mimeType);
        }
        name = name.replace("/", "_").replace("\\", "_").replace(":", "_").trim();
        return name.isEmpty() ? "download.bin" : name;
    }

    // endregion

    private void toast(String message) {
        runOnUiThread(() -> Toast.makeText(this, message, Toast.LENGTH_LONG).show());
    }

    @Override
    public void onDestroy() {
        downloadExecutor.shutdownNow();
        super.onDestroy();
    }
}
