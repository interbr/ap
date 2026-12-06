(function( $ ){

  $.fn.pad = function( options ) {
    var settings = {
      'host'              : 'https://hdfepp.io/pad',
      'baseUrl'           : '/p/',
      'showControls'      : false,
      'showChat'          : false,
      'showLineNumbers'   : false,
      'userName'          : 'unnamed',
      'useMonospaceFont'  : true,
      'noColors'          : false,
      'userColor'         : false,
      'hideQRCode'        : true,
      'alwaysShowChat'    : false,
      'width'             : 100,
      'height'            : 400,
      'border'            : 0,
      'borderStyle'       : 'solid',
      'toggleTextOn'      : 'Disable Rich-text',
      'toggleTextOff'     : 'Enable Rich-text'
    };
    
    var $self = this;
    if (!$self.length) return;
    if (!$self.attr('id')) throw new Error('No "id" attribute');
    
    var useValue = $self[0].tagName.toLowerCase() == 'textarea';
    var selfId = $self.attr('id');
    var epframeId = 'epframe'+ selfId;
    // This writes a new frame if required
    if ( !options.getContents ) {
      if ( options ) {
        $.extend( settings, options );
      }
      
      var iFrameLink = '<iframe id="'+epframeId;
          iFrameLink = iFrameLink +'" name="'+epframeId;
          iFrameLink = iFrameLink +'" src="'+settings.host+settings.baseUrl+settings.padId;
          iFrameLink = iFrameLink + '?showControls='+settings.showControls;
          iFrameLink = iFrameLink + '&showChat='+settings.showChat;
          iFrameLink = iFrameLink + '&showLineNumbers='+settings.showLineNumbers;
          iFrameLink = iFrameLink + '&useMonospaceFont='+settings.useMonospaceFont;
          iFrameLink = iFrameLink + '&userName=' + settings.userName;
          iFrameLink = iFrameLink + '&noColors=' + settings.noColors;
          iFrameLink = iFrameLink + '&userColor=' + settings.userColor;
          iFrameLink = iFrameLink + '&hideQRCode=' + settings.hideQRCode;
          iFrameLink = iFrameLink + '&alwaysShowChat=' + settings.alwaysShowChat;
          iFrameLink = iFrameLink +'" style="border:'+settings.border;
          iFrameLink = iFrameLink +'; border-style:'+settings.borderStyle;
          iFrameLink = iFrameLink +';" width="'+ '100%';//settings.width;
          iFrameLink = iFrameLink +'" height="'+ settings.height; 
          iFrameLink = iFrameLink +'"></iframe>';
      
      
      var $iFrameLink = $(iFrameLink);

      /* Tool-free embed. Etherpad 2 does NOT honor showControls=false in
       * the URL (the client only sends {padId} on connect; the URL params
       * can only ever switch things ON). The pad frame is same-origin
       * (the pad is proxied under the site host), so a stylesheet injected
       * into the pad document hard-hides everything: the toolbar
       * (settings menu, delete pad, saved revisions, star, timeslider,
       * import/export menus), the title bar, the user list and the chat.
       * IMPORTANT: bind the handler to the iframe that is actually in the
       * document — $self.html(htmlString) re-parses the string, so a
       * handler bound to $iFrameLink beforehand would never fire. */
      function attApplyNoTools(frame) {
        try {
          var doc = frame.contentDocument;
          if (!doc || !doc.head) { return false; }
          if (!doc.getElementById('hdfepp-notools')) {
            var st = doc.createElement('style');
            st.id = 'hdfepp-notools';
            st.textContent = '#editbar,#titlebar,#settings,#chatbox,'
              + '#chaticon,#users,#myuser,#userlistbuttonarea,.popup'
              + '{display:none!important}';
            doc.head.appendChild(st);
          }
          return true;
        } catch (err) { return false; /* cross-origin: params only */ }
      }
      function attWatchNoTools(frame) {
        var n = 0;
        var iv = setInterval(function () {
          n++;
          if (n > 25 || !attApplyNoTools(frame)) { clearInterval(iv); }
        }, 600);
      }

      if (useValue) {
        var $toggleLink = $('<a href="#'+ selfId +'">'+ settings.toggleTextOn +'</a>').click(function(){
          var $this = $(this);
          $this.toggleClass('active');
          if ($this.hasClass('active')) $this.text(settings.toggleTextOff);
          $self.pad({getContents: true});
          return false;
        });
        $self
          .hide()
          .after($toggleLink)
          .after($iFrameLink)
        ;
      }
      else {
        $self.html(iFrameLink);
      }

      /* now the iframe exists in the document — attach the no-tools patch */
      var $realFrame = $('#' + epframeId);
      $realFrame.on('load', function () { attWatchNoTools(this); });
      /* Etherpad may already have finished loading before the handler is
       * attached, and DOMContentLoaded-level frames do not always re-fire
       * load — patch right away as well */
      attWatchNoTools($realFrame[0]);
    }

    // This reads the etherpad contents if required
    else {
      var frameUrl = $('#'+ epframeId).attr('src').split('?')[0];
      var contentsUrl = frameUrl + "/export/html";
      var target = $('#'+ options.getContents);

      // perform an ajax call on contentsUrl and write it to the parent
      $.get(contentsUrl, function(data) {
        
        if (target.is(':input')) {
          target.val(data).show();
        }
        else {
          target.html(data);
        }
        
        $('#'+ epframeId).remove();
      });
    }
    
    
    return $self;
  };
})( jQuery );