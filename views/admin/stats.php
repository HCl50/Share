<?php ?>
<?php \App\Core\View::partial('partials/head', ['title' => '数据总览', 'theme' => $theme, 'csrf' => $csrf, 'adminScripts' => true, 'page' => 'stats']); ?>
<?php \App\Core\View::partial('partials/admin_nav', ['active' => 'stats']); ?>
<main class="admin-main" id="stats-app">
  <h1>数据总览</h1>
  <p class="page-sub">全部指标由 SQL 聚合得出；切换时间范围只刷新数据，不整页重载。</p>

  <div class="metrics" id="metrics">
    <div class="metric"><div class="label">加载中…</div><div class="value">—</div></div>
  </div>
  <p class="hint" id="cost-note" style="margin-top:-6px;margin-bottom:18px"></p>

  <section class="card">
    <div class="chart-head">
      <h2>每日 Token（输入 / 输出堆叠）</h2>
      <div class="range-seg">
        <button type="button" data-range="7">7 天</button>
        <button type="button" data-range="30" class="active">30 天</button>
        <button type="button" data-range="90">90 天</button>
      </div>
    </div>
    <div class="chart-box" id="chart-daily"></div>
    <p class="hint">实线/浅底为输入 token，虚线为输入+输出累计；悬停查看当天数值。</p>
  </section>

  <section class="card">
    <h2>按模型 Token 占比（Top 6 + 其他）</h2>
    <div class="chart-box" id="chart-models"></div>
  </section>

  <section class="card">
    <h2>每日请求次数</h2>
    <div class="chart-box" id="chart-requests"></div>
    <p class="hint">包含对话与辅助模型调用；悬停柱形查看当天次数。</p>
  </section>

  <section class="card">
    <h2>健康度</h2>
    <div class="health" id="health"></div>
  </section>

  <section class="card">
    <h2>最近 20 次请求</h2>
    <div class="table-wrap">
      <table class="data">
        <thead>
        <tr>
          <th>时间</th><th>模型</th><th>输入</th><th>输出</th><th>首字延迟</th><th>压缩</th><th>记忆命中</th><th>状态</th>
        </tr>
        </thead>
        <tbody id="recent-body">
        <tr><td colspan="8" class="empty">加载中…</td></tr>
        </tbody>
      </table>
    </div>
    <p class="hint">点击行可跳到对应会话。</p>
  </section>
</main>
<div class="chart-tip" id="chart-tip"></div>
</body>
</html>
