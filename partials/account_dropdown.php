<?php
// partials/account_dropdown.php
// Requires: $cust (array with first_name), $initials
$firstName = htmlspecialchars($cust['first_name'] ?? 'Account');
?>
<div class="acct-dd">
  <button class="acct-dd-trigger" onclick="toggleAcctDD(event)">
    <span class="uav" style="background:var(--primary)"><?= htmlspecialchars($initials) ?></span>
    <span class="acct-name"><?= $firstName ?></span>
    <span class="acct-caret">▾</span>
  </button>
  <div class="acct-dd-menu" id="acctDDMenu">
    <a href="account.php" class="acct-dd-item">👤 My Profile</a>
    <a href="orders.php" class="acct-dd-item">📦 My Orders</a>
    <a href="loyalty.php" class="acct-dd-item">⭐ Loyalty</a>
    <div class="acct-dd-divider"></div>
    <a href="logout.php" class="acct-dd-item acct-dd-danger">🚪 Sign Out</a>
  </div>
</div>
<style>
.acct-dd{position:relative}
.acct-dd-trigger{display:flex;align-items:center;gap:7px;background:transparent;border:none;cursor:pointer;padding:4px 6px;border-radius:8px;transition:.2s}
.acct-dd-trigger:hover{background:var(--bg3)}
.acct-name{font-size:13px;font-weight:600;color:var(--text)}
.acct-caret{font-size:10px;color:var(--text3);transition:.2s}
.acct-dd.open .acct-caret{transform:rotate(180deg)}
.acct-dd-menu{position:absolute;top:calc(100% + 8px);right:0;background:#fff;border:1px solid var(--border);border-radius:10px;box-shadow:var(--shm);min-width:170px;padding:6px;display:none;z-index:60}
.acct-dd.open .acct-dd-menu{display:block}
.acct-dd-item{display:block;padding:9px 12px;border-radius:7px;font-size:13px;font-weight:500;color:var(--text2);text-decoration:none;transition:.2s}
.acct-dd-item:hover{background:var(--bg3);color:var(--text)}
.acct-dd-danger{color:var(--primary)}
.acct-dd-danger:hover{background:var(--pl);color:var(--primary)}
.acct-dd-divider{height:1px;background:var(--border);margin:4px 0}
@media (max-width:560px){.acct-name{display:none}}
</style>
<script>
function toggleAcctDD(e){
  e.stopPropagation();
  document.querySelector('.acct-dd').classList.toggle('open');
}
document.addEventListener('click', () => {
  document.querySelector('.acct-dd')?.classList.remove('open');
});
</script>
