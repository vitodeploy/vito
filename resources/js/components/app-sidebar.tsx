import { NavUser } from '@/components/nav-user';
import { currentPath } from '@/lib/utils';
import {
  Sidebar,
  SidebarContent,
  SidebarFooter,
  SidebarGroup,
  SidebarGroupContent,
  SidebarHeader,
  SidebarMenu,
  SidebarMenuButton,
  SidebarMenuItem,
  SidebarMenuSub,
  SidebarMenuSubItem,
} from '@/components/ui/sidebar';
import { type NavItem, SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import {
  BookOpen,
  ChevronRightIcon,
  CloudUploadIcon,
  CogIcon,
  Folder,
  Globe,
  LayoutDashboardIcon,
  ListEndIcon,
  LogsIcon,
  MousePointerClickIcon,
  NetworkIcon,
  ServerIcon,
  Settings2Icon,
  WorkflowIcon,
  ZapIcon,
} from 'lucide-react';
import AppLogo from './app-logo';
import { PluginNavLink } from '@/components/plugin-nav-link';
import { withPluginItems } from '@/lib/plugin-navigation';
import { Icon } from '@/components/icon';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { useConfigs } from '@/stores/bootstrap-store';
import { Badge } from '@/components/ui/badge';
import { BoxesIcon } from 'lucide-react';

export function AppSidebar({ secondNavItems, secondNavTitle }: { secondNavItems?: NavItem[]; secondNavTitle?: string }) {
  const page = usePage<SharedData>();
  const configs = useConfigs();
  const dashboardUrls = configs?.dashboard_urls;

  const mainNavItems: NavItem[] = [
    {
      title: 'Dashboard',
      href: '/',
      onlyActivePath: '/',
      order: 50,
      icon: LayoutDashboardIcon,
    },
    {
      title: 'Networks',
      href: '/networks',
      order: 50,
      icon: NetworkIcon,
    },
    {
      title: 'Servers',
      href: '/servers',
      order: 100,
      icon: ServerIcon,
    },
    {
      title: 'Sites',
      href: '/sites',
      order: 150,
      icon: MousePointerClickIcon,
    },
    {
      title: 'Applications',
      href: '/applications',
      order: 200,
      icon: BoxesIcon,
      badge: 'Beta',
    },
    {
      title: 'Backups',
      href: '/backups',
      order: 250,
      icon: CloudUploadIcon,
    },
    {
      title: 'Scripts',
      href: '/scripts',
      order: 300,
      icon: ZapIcon,
    },
    {
      title: 'Workflows',
      href: '/workflows',
      order: 350,
      icon: WorkflowIcon,
    },
    {
      title: 'Domains',
      href: '/domains',
      order: 400,
      icon: Globe,
    },
    {
      title: 'Settings',
      href: '/settings',
      order: 450,
      icon: CogIcon,
    },
    {
      title: 'Admin',
      href: '/admin',
      order: 500,
      icon: Settings2Icon,
      hidden: !page.props.auth.user?.is_admin,
    },
  ];

  const footerNavItems: NavItem[] = [
    {
      title: 'Horizon Dashboard',
      href: dashboardUrls?.horizon ?? '#',
      icon: ListEndIcon,
      hidden: !page.props.auth.user?.is_admin || !dashboardUrls,
    },
    {
      title: 'Vito Logs',
      href: dashboardUrls?.logs ?? '#',
      icon: LogsIcon,
      hidden: !page.props.auth.user?.is_admin || !dashboardUrls,
    },
    {
      title: 'Repository',
      href: 'https://github.com/vitodeploy/vito',
      icon: Folder,
    },
    {
      title: 'Documentation',
      href: 'https://vitodeploy.com',
      icon: BookOpen,
    },
  ];

  return (
    <Sidebar collapsible="icon" className="overflow-hidden [&>[data-sidebar=sidebar]]:flex-row">
      <Sidebar collapsible="none" className="h-auto !w-[calc(var(--sidebar-width-icon)_+_1px)] border-r">
        <SidebarHeader>
          <SidebarMenu>
            <SidebarMenuItem>
              <SidebarMenuButton size="lg" asChild className="md:h-8 md:p-0">
                <Link href="/">
                  <Tooltip>
                    <TooltipTrigger>
                      <AppLogo />
                    </TooltipTrigger>
                    <TooltipContent side="right">{page.props.version}</TooltipContent>
                  </Tooltip>
                </Link>
              </SidebarMenuButton>
            </SidebarMenuItem>
          </SidebarMenu>
        </SidebarHeader>
        <SidebarContent>
          <SidebarGroup>
            <SidebarGroupContent className="md:px-0">
              <SidebarMenu>
                {withPluginItems(mainNavItems, configs?.navigation_items, 'main').map((item) => (
                  <SidebarMenuItem key={item.pluginKey ?? `${item.title}-${item.href}`}>
                    <SidebarMenuButton
                      asChild
                      isActive={item.onlyActivePath ? currentPath() === item.href : currentPath().startsWith(item.href)}
                      tooltip={{
                        children: (
                          <span className="flex items-center gap-2">
                            {item.title}
                            {item.badge && <Badge variant="warning">{item.badge}</Badge>}
                          </span>
                        ),
                        hidden: false,
                      }}
                      hidden={item.hidden}
                    >
                      {item.pluginKey ? (
                        <PluginNavLink item={item} />
                      ) : item.external ? (
                        <a href={item.href} target="_blank">
                          {item.icon && <item.icon />}
                          <span>{item.title}</span>
                        </a>
                      ) : (
                        <Link href={item.href}>
                          {item.icon && <item.icon />}
                          <span className="flex items-center gap-2">
                            {item.title}
                            {item.badge && <Badge variant="warning">{item.badge}</Badge>}
                          </span>
                        </Link>
                      )}
                    </SidebarMenuButton>
                  </SidebarMenuItem>
                ))}
              </SidebarMenu>
            </SidebarGroupContent>
          </SidebarGroup>
        </SidebarContent>
        <SidebarFooter className="hidden md:flex">
          <SidebarMenu>
            {footerNavItems.map((item) => (
              <SidebarMenuItem key={`${item.title}-${item.href}`} hidden={item.hidden}>
                <SidebarMenuButton asChild tooltip={{ children: item.title, hidden: false }}>
                  <a href={item.href} target="_blank" rel="noopener noreferrer">
                    {item.icon && <Icon iconNode={item.icon} />}
                    <span className="sr-only">{item.title}</span>
                  </a>
                </SidebarMenuButton>
              </SidebarMenuItem>
            ))}
          </SidebarMenu>
          <NavUser />
        </SidebarFooter>
      </Sidebar>

      {secondNavItems && secondNavItems.length > 0 && (
        <Sidebar collapsible="none" className="flex min-w-0 flex-1">
          <SidebarHeader className="hidden h-12 border-b p-0 md:flex">
            <div className="flex h-full items-center p-2">
              <span className="max-w-[200px] truncate overflow-ellipsis">{secondNavTitle}</span>
            </div>
          </SidebarHeader>
          <SidebarContent>
            <SidebarGroup>
              <SidebarGroupContent>
                <SidebarMenu>
                  {secondNavItems.map((item) => {
                    const isActive = item.onlyActivePath ? currentPath() === item.href : currentPath().startsWith(item.href);

                    if (item.children && item.children.length > 0) {
                      const groupActive =
                        isActive ||
                        item.children.some((childItem) =>
                          childItem.hidden
                            ? false
                            : childItem.onlyActivePath
                              ? currentPath() === childItem.href
                              : currentPath().startsWith(childItem.href),
                        );

                      return (
                        <Collapsible key={`${item.title}-${item.href}`} defaultOpen={groupActive} className="group/collapsible">
                          <SidebarMenuItem>
                            <CollapsibleTrigger asChild>
                              <SidebarMenuButton disabled={item.isDisabled || false} hidden={item.hidden}>
                                {item.icon && <item.icon />}
                                <span>{item.title}</span>
                                <ChevronRightIcon className="ml-auto transition-transform group-data-[state=open]/collapsible:rotate-90" />
                              </SidebarMenuButton>
                            </CollapsibleTrigger>
                            <CollapsibleContent>
                              <SidebarMenuSub>
                                {item.children.map((childItem) => (
                                  <SidebarMenuSubItem key={childItem.pluginKey ?? `${childItem.title}-${childItem.href}`} hidden={childItem.hidden}>
                                    <SidebarMenuButton
                                      asChild
                                      isActive={
                                        childItem.onlyActivePath ? currentPath() === childItem.href : currentPath().startsWith(childItem.href)
                                      }
                                    >
                                      {childItem.pluginKey ? (
                                        <PluginNavLink item={childItem} />
                                      ) : childItem.external ? (
                                        <a href={childItem.href} target="_blank">
                                          {childItem.icon && <childItem.icon />}
                                          <span>{childItem.title}</span>
                                        </a>
                                      ) : (
                                        <Link href={childItem.href}>
                                          {childItem.icon && <childItem.icon />}
                                          <span>{childItem.title}</span>
                                        </Link>
                                      )}
                                    </SidebarMenuButton>
                                  </SidebarMenuSubItem>
                                ))}
                              </SidebarMenuSub>
                            </CollapsibleContent>
                          </SidebarMenuItem>
                        </Collapsible>
                      );
                    }

                    return (
                      <SidebarMenuItem key={item.pluginKey ?? `${item.title}-${item.href}`} hidden={item.hidden}>
                        <SidebarMenuButton isActive={isActive} asChild>
                          {item.pluginKey ? (
                            <PluginNavLink item={item} />
                          ) : item.external ? (
                            <a href={item.href} target="_blank">
                              {item.icon && <item.icon />}
                              <span>{item.title}</span>
                            </a>
                          ) : (
                            <Link
                              href={item.isDisabled ? '#' : item.href}
                              disabled={item.isDisabled || false}
                              className={item.isDisabled ? 'pointer-events-none opacity-50' : ''}
                            >
                              {item.icon && <item.icon />}
                              <span>{item.title}</span>
                            </Link>
                          )}
                        </SidebarMenuButton>
                      </SidebarMenuItem>
                    );
                  })}
                </SidebarMenu>
              </SidebarGroupContent>
            </SidebarGroup>
          </SidebarContent>
        </Sidebar>
      )}
    </Sidebar>
  );
}
