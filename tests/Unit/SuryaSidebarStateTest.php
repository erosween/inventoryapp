<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class SuryaSidebarStateTest extends TestCase
{
    public function test_collapsed_sidebar_is_applied_before_paint_without_hover_reveal(): void
    {
        $root = dirname(__DIR__, 2);
        $boot = file_get_contents($root.'/resources/views/surya/partials/sidebar-boot.blade.php');
        $css = file_get_contents($root.'/public/css/surya-sidebar.css');

        $this->assertStringContainsString("localStorage.getItem('surya-sidebar-collapsed')", $boot);
        $this->assertStringContainsString("root.classList.add('surya-sidebar-precollapsed')", $boot);
        $this->assertStringContainsString("root.classList.add('surya-sidebar-initializing')", $boot);
        $this->assertStringContainsString("root.classList.remove('surya-sidebar-initializing')", $boot);
        $this->assertStringContainsString('window.innerWidth > 1100', $boot);
        $this->assertStringContainsString('html.surya-sidebar-precollapsed .enterprise-sidebar{transform:translateX(-100%)}', $css);
        $this->assertStringContainsString('html.surya-sidebar-precollapsed .surya-workspace-main{width:100%!important;margin-left:0!important}', $css);
        $this->assertStringContainsString('html.surya-sidebar-initializing .enterprise-sidebar', $css);
        $this->assertStringContainsString('height:100svh', $css);
        $this->assertStringContainsString('@media(max-width:1100px)', $css);
        $this->assertStringContainsString("background-image:linear-gradient(180deg,rgba(30,0,5,.48) 0%,rgba(75,0,12,.42) 55%,rgba(145,0,18,.38) 100%),url('/assets/img/surya-sidebar-bg.png')", $css);
        $this->assertStringNotContainsString('background:linear-gradient(180deg,#3a000a 0%,#970017 52%,#d10b20 100%)', $css);
        $this->assertStringNotContainsString('sidebar-collapsed .enterprise-sidebar:hover', $css);
    }
}
