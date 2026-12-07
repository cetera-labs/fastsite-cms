Ext.define('Cetera.Viewport', {
    extend: 'Ext.container.Viewport',
    requires: [
        'Ext.layout.container.Border',
		'Cetera.main.Navigation',
		'Cetera.main.Tree',
		'Cetera.ai.Panel'
    ],

    layout: 'border',

    items: [
        Ext.create('Cetera.main.Header',{
            region: 'north',
            margins:'0 0 5 0',
        }),    
        tabs,
        {
            region:'west',
            id:'west-panel',
            split:true,
            stateId: 'stateMainViewport',
            stateful: true,			
            width: 300,
            minSize: 175,
            maxSize: 400,
            border: false,
            margins:'0 0 0 5',
            layout: 'border',
            items: [ 
				Ext.create('Cetera.main.Navigation',{
					region: 'center'
				}),
				Ext.create('Ext.Panel', {
					region:'south',
					height: '50%',
					layout:'fit',
					split: true,
					stateId: 'stateMainStructure',
					stateful: true,		
					collapsible: true,					
					
					items:  Ext.create('Ext.TabPanel',{  
						border: false,
						activeTab: 0,
						deferredRender:false,                           
						items: [
							mainTree
						]
					})
				}) 
            ]
        }        
    ],
    
    initComponent : function(config) {    
    
		// ИИ-ассистент справа: панель видна на любой вкладке, а не только на «Добро
		// пожаловать». Включают ассистента настройкой ai_assistant, Config.ai кладёт
		// include/config.php.
		if (Config.ai) {
			this.items = this.items.concat([
				Ext.create('Cetera.ai.Panel', {
					region: 'east',
					margins: '0 5 0 0'
				})
			]);
		}
	
        this.callParent(arguments);
    
    }

});