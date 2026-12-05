
  /* add http:// to URL fields on blur or when enter is pressed */
  document.addEventListener('DOMContentLoaded', function() {
    function addDefaultScheme(target) {
      if(target.value.match(/^(?!https?:).+\..+/)) {
        target.value = "https://"+target.value;
      }
    }
    var elements = document.querySelectorAll("input[type=url]");
    Array.prototype.forEach.call(elements, function(el, i){
      el.addEventListener("blur", function(e){
        addDefaultScheme(e.target);
      });
      el.addEventListener("keydown", function(e){
        if(e.keyCode == 13) {
          addDefaultScheme(e.target);
        }
      });
    });
  });

  /* Ask before submitting a form that has a data-confirm message. The message
     is read as text from the attribute, so nothing in it is run as script. */
  document.addEventListener('submit', function(e) {
    var message = e.target.getAttribute && e.target.getAttribute('data-confirm');
    if(message && !window.confirm(message)) {
      e.preventDefault();
    }
  });
