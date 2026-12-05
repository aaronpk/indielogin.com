<?php $this->layout('layout', ['title' => $title, 'nofooter' => true]) ?>

<div class="container container-narrow">

  <p>Enter your URL to sign in.</p>

  <div class="login-details">
    <p>Log in to <a href="<?= e($client_id) ?>"><?= e($client_id) ?></a></p>

    <form action="/authorize" method="get">
      <div class="form-group">
        <input type="url" placeholder="example.com" name="me" id="me" class="form-control">
      </div>

      <input type="hidden" name="client_id" value="<?= e($client_id) ?>">
      <input type="hidden" name="redirect_uri" value="<?= e($redirect_uri) ?>">
      <input type="hidden" name="state" value="<?= e($state) ?>">
      <input type="hidden" name="code_challenge" value="<?= e($code_challenge) ?>">

      <button class="btn btn-primary">Sign In</button>
    </form>
  </div>

</div>
<script src="<?= e(asset('/assets/fedcm.js')) ?>"></script>
<script nonce="<?= e(csp_nonce()) ?>">
$(function(){
  // Save the URL entered and restore it next time they come back
  if(window.localStorage) {
    $("form").on("submit", function(e){
      window.localStorage.setItem('me', $("#me").val());
    });
    if(me=window.localStorage.getItem('me')) {
      $("#me").val(me);
    }
  }
});
</script>
